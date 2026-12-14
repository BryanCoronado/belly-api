<?php

namespace Belly\AgenteIa\Services;

use Belly\AgenteIa\Domain\ConfigHerramientas;
use Belly\AgenteIa\Domain\ContextoAtencion;
use Belly\AgenteIa\Domain\Identificador;
use Belly\AgenteIa\Domain\Indicaciones;
use Belly\AgenteIa\Domain\ModeloLenguaje;
use DomainException;

/**
 * Junta lo que sabe el agente con la conversación y le pide la respuesta al modelo.
 * Si el agente usa herramientas, repite: el modelo pide una herramienta, se ejecuta y se le devuelve el resultado,
 * hasta que contesta con texto o pasa el chat a una persona.
 */
class RespondedorIa
{
    /** Vueltas de herramientas por mensaje del cliente y tiempo total, para no dejar al cliente esperando. */
    private const MAX_VUELTAS = 6;
    private const SEGUNDOS_TOTALES = 45;
    private const MAX_FOTOS_A_LEER = 2;
    private const MAX_BYTES_FOTO = 5 * 1024 * 1024;

    public function __construct(
        private readonly AgenteRepositorio $repositorio,
        private readonly ModeloLenguaje $modelo,
        private readonly ?RepositorioHerramientas $datos = null
    ) {
    }

    /**
     * @param array<string, mixed> $agente
     * @param list<array{rol: string, texto: string, foto?: array{id: string, ruta?: string, data_url?: string}}> $charla rol = cliente | asistente
     * @param array<string, mixed> $contexto lo que ya se sabía del chat
     * @param int|null $idConversacion null = chat de prueba (no envía ni guarda nada)
     * @param callable|null $enviarFoto fn(string $url, string $texto): bool
     * @return array{texto: ?string, traspaso: ?string, contexto: array<string, mixed>, fotos: list<array{url: string, texto: string}>, lecturas: array<string, string>, registro: list<string>}
     */
    public function responder(
        int $idEmpresa,
        array $agente,
        array $charla,
        ?string $nombreCliente = null,
        array $contexto = [],
        ?int $idConversacion = null,
        ?callable $enviarFoto = null
    ): array {
        $conexion = $this->repositorio->conexionDeAgente($idEmpresa, $agente);
        if ($conexion === null) {
            throw new DomainException('Primero conecta tu cuenta de OpenAI.');
        }

        $config = ConfigHerramientas::normalizar($agente['herramientas'] ?? null);
        $herramientas = new Herramientas($this->datos ?? new RepositorioHerramientas(), $idEmpresa, $config, $idConversacion, ContextoAtencion::limpiar($contexto), $enviarFoto);
        $lecturas = $this->leerFotos($conexion['api_key'], $agente, $config, $charla, $herramientas);

        $sistema = Indicaciones::sistema(
            $agente,
            $this->repositorio->nombreEmpresa($idEmpresa),
            $this->repositorio->conocimiento((int) $agente['id']),
            $agente['usar_catalogo'] && ! $config['activo'] ? $this->repositorio->catalogoTexto($idEmpresa) : '',
            $nombreCliente,
            $config,
            $herramientas->contexto
        );

        $mensajes = [['role' => 'system', 'content' => $sistema]];
        foreach (array_slice($charla, -Indicaciones::MAX_HISTORIAL) as $linea) {
            $texto = trim($linea['texto']);
            if (isset($linea['foto']['id'], $lecturas[$linea['foto']['id']])) {
                $texto = trim($lecturas[$linea['foto']['id']] . ' ' . $texto);
            }
            if ($texto !== '') {
                $mensajes[] = ['role' => $linea['rol'] === 'cliente' ? 'user' : 'assistant', 'content' => mb_substr($texto, 0, 2000)];
            }
        }

        $inicio = time();
        $texto = null;
        for ($vuelta = 1; $vuelta <= self::MAX_VUELTAS; $vuelta++) {
            $paso = $this->modelo->conversar($conexion['api_key'], $agente['modelo'], $mensajes, (float) $agente['temperatura'], $herramientas->definiciones());
            $texto = $paso['texto'];
            if ($paso['llamadas'] === []) {
                break;
            }

            $mensajes[] = $paso['mensaje'];
            foreach ($paso['llamadas'] as $llamada) {
                $resultado = $herramientas->ejecutar($llamada['nombre'], $llamada['argumentos']);
                $mensajes[] = ['role' => 'tool', 'tool_call_id' => $llamada['id'], 'content' => json_encode($resultado, JSON_UNESCAPED_UNICODE)];
            }
            if ($herramientas->traspaso !== null) {
                $texto = $herramientas->traspaso['mensaje_cliente'] !== '' ? $herramientas->traspaso['mensaje_cliente'] : $texto;
                break;
            }
            if ($vuelta === self::MAX_VUELTAS || time() - $inicio > self::SEGUNDOS_TOTALES) {
                $texto = null;
                $herramientas->traspaso = ['motivo' => 'El asistente no llegó a una respuesta', 'mensaje_cliente' => ''];
                break;
            }
        }

        return [
            'texto' => $texto,
            'traspaso' => $herramientas->traspaso['motivo'] ?? null,
            'contexto' => $herramientas->contexto,
            'fotos' => $herramientas->fotos,
            'lecturas' => $lecturas,
            'registro' => $herramientas->registro,
        ];
    }

    /**
     * Lee con IA las fotos que mandó el cliente (una sola vez cada una) y valida lo leído.
     * Devuelve el texto que reemplaza a cada foto en la conversación.
     *
     * @param array<string, mixed> $agente
     * @param array<string, mixed> $config
     * @param list<array<string, mixed>> $charla
     * @return array<string, string> id de la foto => texto
     */
    private function leerFotos(string $apiKey, array $agente, array $config, array $charla, Herramientas $herramientas): array
    {
        $fotos = array_values(array_filter(array_slice($charla, -Indicaciones::MAX_HISTORIAL), static fn (array $l): bool => isset($l['foto']['id'])));
        if ($fotos === []) {
            return [];
        }
        $leer = $config['activo'] && $config['leer_fotos'] && $config['campos'] !== [];
        $campos = array_column($config['campos'], null, 'clave');

        $textos = [];
        $leidas = 0;
        foreach (array_reverse($fotos) as $linea) {
            $id = (string) $linea['foto']['id'];
            if (! $leer) {
                $textos[$id] = '[Envió una imagen]';
                continue;
            }
            if (! isset($herramientas->contexto['fotos'][$id])) {
                if ($leidas >= self::MAX_FOTOS_A_LEER) {
                    $textos[$id] = '[Envió una imagen]';
                    continue;
                }
                $leidas++;
                $herramientas->contexto['fotos'][$id] = ['lectura' => $this->leerFoto($apiKey, $agente['modelo'], $linea['foto'], $campos)];
            }

            $lectura = $herramientas->contexto['fotos'][$id]['lectura'];
            $partes = [];
            foreach ($lectura as $clave => $valor) {
                $partes[] = ($campos[$clave]['etiqueta'] ?? $clave) . ': ' . $valor;
            }
            $textos[$id] = $partes !== []
                ? '[Envió una foto. Lectura automática: ' . implode('; ', $partes) . ']'
                : '[Envió una foto, pero no se pudo leer ningún dato con claridad: pídele que lo escriba]';
        }

        return $textos;
    }

    /**
     * @param array{id: string, ruta?: string, data_url?: string} $foto
     * @param array<string, array<string, mixed>> $campos
     * @return array<string, string> solo los datos que se leyeron y tienen un formato válido
     */
    private function leerFoto(string $apiKey, string $modelo, array $foto, array $campos): array
    {
        $dataUrl = $foto['data_url'] ?? null;
        if ($dataUrl === null && isset($foto['ruta'])) {
            $dataUrl = self::dataUrlDeArchivo($foto['ruta']);
        }
        if ($dataUrl === null) {
            return [];
        }

        $pedir = [];
        foreach ($campos as $clave => $campo) {
            $pedir[$clave] = $campo['etiqueta'] . match ($campo['formato']) {
                'vin' => ' (VIN / número de serie o chasis, 17 caracteres)',
                'placa' => ' (placa o matrícula)',
                default => '',
            };
        }

        try {
            $leido = $this->modelo->leerImagen($apiKey, $modelo, $dataUrl, $pedir);
        } catch (\Throwable $e) {
            log_message('error', '[IA] No se pudo leer la foto: ' . $e->getMessage());

            return [];
        }

        $validos = [];
        foreach ($leido as $clave => $valor) {
            if ($valor === null || ! isset($campos[$clave])) {
                continue;
            }
            $formato = $campos[$clave]['formato'];
            $normal = Identificador::normalizar($valor, $formato);
            if (Identificador::valido($normal, $formato)) {
                $validos[$clave] = in_array($formato, ['placa', 'vin', 'numero'], true) ? $normal : mb_substr(trim($valor), 0, 80);
            }
        }

        return $validos;
    }

    /** Foto recibida por WhatsApp (guardada en writable/) como data URL para enviarla a la IA. */
    public static function dataUrlDeArchivo(string $ruta): ?string
    {
        $relativa = ltrim(str_replace(['..', '\\'], ['', '/'], $ruta), '/');
        $archivo = WRITEPATH . $relativa;
        if (! is_file($archivo) && is_file(WRITEPATH . 'uploads/' . $relativa)) {
            $archivo = WRITEPATH . 'uploads/' . $relativa;
        }
        if (! is_file($archivo) || filesize($archivo) > self::MAX_BYTES_FOTO) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($archivo) ?: '';
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return null;
        }

        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($archivo));
    }
}
