<?php

namespace Belly\AgenteIa\Services;

use Belly\AgenteIa\Domain\Busqueda;
use Belly\AgenteIa\Domain\Compatibilidad;
use Belly\AgenteIa\Domain\ConfigHerramientas;
use Belly\AgenteIa\Domain\ContextoAtencion;
use Belly\AgenteIa\Domain\Identificador;
use Belly\AgenteIa\Domain\OfertaProducto;

/**
 * Las funciones que la IA puede usar mientras atiende: identificar al cliente, buscar en el catálogo,
 * enviar la foto de un producto y pasar el chat a un vendedor. Lo que devuelven es lo único que la IA
 * sabe de precios, stock y compatibilidad, así no inventa.
 * Sin conversación (chat de prueba) no envía nada por WhatsApp ni guarda pendientes: lo junta para mostrarlo.
 */
class Herramientas
{
    public const PASAR = 'pasar_a_asesor';
    public const ANOTAR = 'anotar_datos';
    public const IDENTIFICAR = 'identificar_cliente';
    public const BUSCAR = 'buscar_productos';
    public const FOTO = 'enviar_foto_producto';

    private const MAX_RESULTADOS = 5;
    private const MAX_FOTOS_POR_TURNO = 3;
    private const CANDIDATOS = 300;
    private const TIPOS_TRASPASO = ['compra', 'sin_registro', 'sin_stock', 'mayor', 'reclamo', 'otro'];

    /** @var array<string, mixed> */
    public array $contexto;
    /** @var array<string, mixed>|null motivo y datos del pase a un vendedor, si la IA lo pidió */
    public ?array $traspaso = null;
    /** @var list<array{url: string, texto: string}> fotos que se enviarían (chat de prueba) */
    public array $fotos = [];
    /** @var list<string> qué hizo, para el chat de prueba */
    public array $registro = [];

    private int $fotosEnviadas = 0;
    /** @var callable|null fn(string $url, string $texto): bool */
    private $enviarFoto;

    /**
     * @param array<string, mixed> $config ConfigHerramientas normalizada
     * @param array<string, mixed> $contexto ContextoAtencion limpio
     */
    public function __construct(
        private readonly RepositorioHerramientas $repositorio,
        private readonly int $idEmpresa,
        private readonly array $config,
        private readonly ?int $idConversacion,
        array $contexto,
        ?callable $enviarFoto = null
    ) {
        $this->contexto = $contexto;
        $this->enviarFoto = $enviarFoto;
    }

    /** @return list<array<string, mixed>> */
    public function definiciones(): array
    {
        $activo = $this->config['activo'];
        $pasar = [
            'motivo' => ['type' => 'string', 'description' => 'Por qué se pasa, en pocas palabras.'],
            'mensaje_cliente' => ['type' => 'string', 'description' => 'Mensaje corto para avisar al cliente que lo atenderá una persona.'],
        ];
        if ($activo) {
            $pasar += [
                'tipo' => ['type' => 'string', 'enum' => self::TIPOS_TRASPASO, 'description' => 'compra = quiere comprar o separar; sin_registro = no está en la base o no hay resultados; sin_stock; mayor = pide por mayor algo que solo se vende por menor.'],
                'producto' => ['type' => 'string', 'description' => 'Producto que quiere (nombre y marca), si hay uno.'],
                'precio' => ['type' => 'string', 'description' => 'Precio cotizado, tal como lo dio buscar_productos.'],
                'tipo_venta' => ['type' => 'string', 'enum' => ['menor', 'mayor']],
                'cantidad' => ['type' => 'integer', 'description' => 'Unidades que pide el cliente.'],
            ];
        }
        $lista = [
            self::funcion(self::PASAR, 'Pasa la conversación a una persona del equipo (vendedor).', $pasar, ['motivo']),
            self::funcion(
                self::ANOTAR,
                'Guarda los datos que el cliente acaba de escribir: nombre, cédula, correo, teléfono, dirección, quién recibe. Solo lo que él escribió, sin inventar. Úsala antes de confirmarle el resumen.',
                [
                    'datos' => [
                        'type' => 'array',
                        'description' => 'Cada dato con su nombre y el valor que escribió el cliente.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'etiqueta' => ['type' => 'string', 'description' => 'Nombre del dato. Ej: Cédula'],
                                'valor' => ['type' => 'string', 'description' => 'Texto del cliente, tal cual.'],
                            ],
                            'required' => ['etiqueta', 'valor'],
                        ],
                    ],
                ],
                ['datos']
            ),
        ];
        if (! $activo) {
            return $lista;
        }

        if ($this->config['campos'] !== []) {
            $propiedades = [];
            foreach ($this->config['campos'] as $campo) {
                $propiedades[$campo['clave']] = ['type' => 'string', 'description' => $campo['etiqueta'] . match ($campo['formato']) {
                    'vin' => ' (17 caracteres)',
                    'placa' => ' (solo letras y números)',
                    'numero' => ' (número)',
                    default => '',
                }];
            }
            $lista[] = self::funcion(
                self::IDENTIFICAR,
                'Registra los datos que dio el cliente (o que salieron de su foto) y busca en la base de la empresa. Úsala cada vez que el cliente dé uno de estos datos.',
                $propiedades,
                []
            );
        }

        $lista[] = self::funcion(self::BUSCAR, 'Busca en el catálogo. Devuelve precio, disponibilidad y compatibilidad con los datos del cliente ya identificados.', [
            'consulta' => ['type' => 'string', 'description' => 'Qué busca el cliente (p. ej. «pastillas de freno delanteras» o un código).'],
            'por_mayor' => ['type' => 'boolean', 'description' => 'true solo si el cliente pidió precio por mayor o una cantidad grande.'],
            'cantidad' => ['type' => 'integer', 'description' => 'Unidades que pidió el cliente, si dijo una cantidad.'],
        ], []);

        if ($this->config['enviar_fotos']) {
            $lista[] = self::funcion(self::FOTO, 'Envía al cliente la foto de un producto que devolvió buscar_productos (tiene_foto = true).', [
                'id_producto' => ['type' => 'integer'],
            ], ['id_producto']);
        }

        return $lista;
    }

    /** @param array<string, mixed> $argumentos @return array<string, mixed> */
    public function ejecutar(string $nombre, array $argumentos): array
    {
        return match ($nombre) {
            self::PASAR => $this->pasar($argumentos),
            self::ANOTAR => $this->anotar($argumentos),
            self::IDENTIFICAR => $this->config['activo'] ? $this->identificar($argumentos) : $this->desconocida($nombre),
            self::BUSCAR => $this->config['activo'] ? $this->buscar($argumentos) : $this->desconocida($nombre),
            self::FOTO => $this->config['activo'] && $this->config['enviar_fotos'] ? $this->foto($argumentos) : $this->desconocida($nombre),
            default => $this->desconocida($nombre),
        };
    }

    // ───────────── herramientas ─────────────

    /** @param array<string, mixed> $a @return array<string, mixed> */
    private function anotar(array $a): array
    {
        $items = $a['datos'] ?? [];
        if (isset($a['etiqueta']) || isset($a['valor'])) {
            $items = [$a];
        }
        $guardados = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $etiqueta = trim((string) ($item['etiqueta'] ?? ''));
            $valor = trim((string) ($item['valor'] ?? ''));
            if ($etiqueta === '' || $valor === '' || in_array(strtolower($valor), ['null', 'desconocido', 'n/a'], true)) {
                continue;
            }
            $clave = ConfigHerramientas::clave($etiqueta);
            if ($clave === '') {
                continue;
            }
            $this->contexto['datos'][$clave] = mb_substr($valor, 0, 120);
            $this->contexto['etiquetas'][$clave] = mb_substr($etiqueta, 0, 80);
            $guardados[$clave] = $this->contexto['datos'][$clave];
        }
        $this->contexto = ContextoAtencion::limpiar($this->contexto);
        if ($guardados === []) {
            return ['error' => 'No llegó ningún dato para guardar.'];
        }
        $this->registro[] = 'Anotó: ' . self::lista($guardados);

        return ['ok' => true, 'datos' => $this->contexto['datos']];
    }

    /** @param array<string, mixed> $a @return array<string, mixed> */
    private function identificar(array $a): array
    {
        $nuevos = [];
        $errores = [];
        foreach ($this->config['campos'] as $campo) {
            $valor = is_scalar($a[$campo['clave']] ?? null) ? trim((string) $a[$campo['clave']]) : '';
            if ($valor === '' || in_array(strtolower($valor), ['null', 'desconocido', 'n/a'], true)) {
                continue;
            }
            $normal = Identificador::normalizar($valor, $campo['formato']);
            if (! Identificador::valido($normal, $campo['formato'])) {
                $errores[] = "{$campo['etiqueta']} «{$valor}» no tiene un formato válido";
                continue;
            }
            $nuevos[$campo['clave']] = $campo['tipo'] === 'identificador' || $campo['formato'] === 'numero' ? $normal : mb_substr($valor, 0, 80);
        }
        if ($nuevos === [] && $errores !== []) {
            $this->registro[] = 'Datos no válidos: ' . implode('; ', $errores);

            return ['error' => implode('; ', $errores), 'indicacion' => 'Pide al cliente que revise el dato y lo escriba de nuevo. No lo corrijas tú ni lo completes.'];
        }

        $identificadores = ConfigHerramientas::identificadores($this->config);
        // Otra placa u otro VIN = otro vehículo: no se mezcla con lo que se sabía del anterior.
        $otro = false;
        foreach ($identificadores as $campo) {
            $antes = $this->contexto['datos'][$campo['clave']] ?? null;
            $otro = $otro || ($antes !== null && isset($nuevos[$campo['clave']]) && $antes !== $nuevos[$campo['clave']]);
        }
        $datos = $otro ? $nuevos : array_merge($this->contexto['datos'], $nuevos);

        $encontrado = null;
        $fuente = null;
        foreach ($identificadores as $campo) {
            if (isset($datos[$campo['clave']]) && ($ref = $this->repositorio->referencia($this->idEmpresa, $campo['clave'], $datos[$campo['clave']])) !== null) {
                $encontrado = $ref;
                $fuente = $campo['etiqueta'] . ' registrada';
                break;
            }
        }
        if ($encontrado === null) {
            foreach ($identificadores as $campo) {
                $valor = $datos[$campo['clave']] ?? '';
                if ($campo['prefijo'] !== null && strlen($valor) >= $campo['prefijo']
                    && ($ref = $this->repositorio->referenciaPorPrefijo($this->idEmpresa, $campo['clave'], substr($valor, 0, $campo['prefijo']))) !== null) {
                    $encontrado = array_diff_key($ref, array_flip(array_column($identificadores, 'clave')));
                    $fuente = "mismo modelo por los primeros {$campo['prefijo']} caracteres del {$campo['etiqueta']}";
                    break;
                }
            }
        }

        $registrado = false;
        if ($encontrado === null || ! str_ends_with((string) $fuente, 'registrada')) {
            foreach ($identificadores as $campo) {
                if (isset($nuevos[$campo['clave']])) {
                    $registrado = $this->registrarFaltante($campo['clave'], $nuevos[$campo['clave']], array_merge($datos, $encontrado ?? []));
                    break;
                }
            }
        }

        if ($encontrado !== null) {
            $datos = array_merge($datos, array_filter($encontrado, static fn (string $v): bool => $v !== ''));
        } elseif (array_diff_key($datos, array_flip(array_column($identificadores, 'clave'))) !== []) {
            $fuente = 'datos que dio el cliente';
        }
        $this->contexto['datos'] = ContextoAtencion::limpiar(['datos' => $datos])['datos'];
        $this->contexto['fuente'] = $fuente;
        $this->registro[] = 'Identificó: ' . self::lista($this->contexto['datos']) . ($fuente !== null ? " ({$fuente})" : ' (no está en la base)');

        $respuesta = ['encontrado' => $encontrado !== null, 'fuente' => $fuente, 'datos' => $this->contexto['datos']];
        if ($errores !== []) {
            $respuesta['errores'] = implode('; ', $errores);
        }
        if ($encontrado === null) {
            $faltan = array_values(array_map(
                static fn (array $c): string => $c['etiqueta'],
                array_filter($this->config['campos'], fn (array $c): bool => $c['tipo'] === 'dato' && ! isset($this->contexto['datos'][$c['clave']]))
            ));
            $respuesta['indicacion'] = $fuente === null
                ? 'No está en la base' . ($faltan !== [] ? '. Pide estos datos: ' . implode(', ', $faltan) . '.' : '. Si no puedes avanzar, pasa a un vendedor.')
                : 'Busca con los datos que dio el cliente.';
        }
        if ($registrado) {
            $respuesta['nota'] = 'Quedó anotado en «' . $this->config['nombre_faltantes'] . '» para que el equipo lo registre. No se lo menciones al cliente.';
        }

        return $respuesta;
    }

    /** @param array<string, mixed> $a @return array<string, mixed> */
    private function buscar(array $a): array
    {
        $consulta = is_scalar($a['consulta'] ?? null) ? mb_substr(trim((string) $a['consulta']), 0, 200) : '';
        $porMayor = filter_var($a['por_mayor'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $cantidad = isset($a['cantidad']) && is_numeric($a['cantidad']) && (int) $a['cantidad'] > 0 ? (int) $a['cantidad'] : null;

        if ($consulta !== '') {
            $this->contexto['busca'] = $consulta;
            if ($this->idConversacion !== null) {
                $this->repositorio->anotarBusqueda($this->idConversacion, $consulta);
            }
        }
        $palabras = Busqueda::palabras($consulta);
        $datos = $this->contexto['datos'];
        if ($palabras === [] && $datos === []) {
            return ['error' => 'Falta saber qué producto busca el cliente.'];
        }

        $prefijos = [];
        foreach ($this->config['campos'] as $campo) {
            if ($campo['prefijo'] !== null) {
                $prefijos[$campo['clave']] = $campo['prefijo'];
            }
        }

        $candidatos = [];
        $descartados = 0;
        $mejor = 0;
        foreach ($this->repositorio->productos($this->idEmpresa, $palabras, self::CANDIDATOS) as $p) {
            $texto = implode(' ', [$p['nombre'], $p['codigo'] ?? '', $p['marca'] ?? '', $p['equivalentes'] ?? '', $p['familia'] ?? '', $p['descripcion'] ?? '', $p['detalles'] ?? '']);
            $puntaje = $palabras === [] ? 1 : Busqueda::puntaje($palabras, $texto);
            if ($puntaje === 0) {
                continue;
            }
            $compatibilidad = Compatibilidad::evaluar(json_decode((string) ($p['aplica_a'] ?? ''), true), $datos, $prefijos);
            if ($compatibilidad === null) {
                $descartados++;
                continue;
            }
            $mejor = max($mejor, $puntaje);
            $candidatos[] = ['p' => $p, 'puntaje' => $puntaje, 'compatibilidad' => $compatibilidad];
        }

        $orden = [Compatibilidad::EXACTA => 0, Compatibilidad::POSIBLE => 1, Compatibilidad::SIN_DATO => 2];
        $candidatos = array_filter($candidatos, static fn (array $c): bool => $c['puntaje'] === $mejor);
        usort($candidatos, static fn (array $x, array $y): int => [$orden[$x['compatibilidad']], -$x['puntaje']] <=> [$orden[$y['compatibilidad']], -$y['puntaje']]);
        $ofertas = array_map(
            fn (array $c): array => OfertaProducto::presentar($c['p'], $this->config, $porMayor, $cantidad, $c['compatibilidad']),
            array_slice($candidatos, 0, self::MAX_RESULTADOS)
        );
        $this->contexto = ContextoAtencion::anotarCotizados($this->contexto, $ofertas);
        $this->registro[] = 'Buscó «' . ($consulta !== '' ? $consulta : 'todo lo compatible') . '»' . ($porMayor ? ' por mayor' : '') . ': ' . count($ofertas) . ' resultado(s)';

        if ($ofertas === []) {
            return [
                'resultados' => [],
                'descartados_por_no_ser_compatibles' => $descartados,
                'indicacion' => 'No hay resultados: di «' . $this->config['mensaje_sin_resultado'] . '» y llama a pasar_a_asesor con tipo sin_registro.',
            ];
        }

        return [
            'resultados' => $ofertas,
            'compatibilidad' => 'exacta = le sirve según su registro · posible = coincide con lo que dio, puede faltar un dato · no registrada = no confirmes que le sirve.',
        ];
    }

    /** @param array<string, mixed> $a @return array<string, mixed> */
    private function foto(array $a): array
    {
        if ($this->fotosEnviadas >= self::MAX_FOTOS_POR_TURNO) {
            return ['error' => 'Ya enviaste suficientes fotos en este mensaje.'];
        }
        $producto = isset($a['id_producto']) && is_numeric($a['id_producto']) ? $this->repositorio->producto($this->idEmpresa, (int) $a['id_producto']) : null;
        if ($producto === null) {
            return ['error' => 'Ese producto no existe. Usa un id que devolvió buscar_productos.'];
        }
        $url = OfertaProducto::foto($producto);
        if ($url === null) {
            return ['error' => 'Ese producto no tiene foto.'];
        }
        $texto = trim($producto['nombre'] . (trim((string) ($producto['marca'] ?? '')) !== '' ? ' · ' . $producto['marca'] : ''));

        if ($this->idConversacion === null) {
            $this->fotos[] = ['url' => $url, 'texto' => $texto];
        } elseif ($this->enviarFoto === null || ! ($this->enviarFoto)($url, $texto)) {
            return ['error' => 'No se pudo enviar la foto. Sigue sin ella.'];
        }
        $this->fotosEnviadas++;
        $this->registro[] = 'Envió la foto de «' . $texto . '»';

        return ['enviada' => true];
    }

    /** @param array<string, mixed> $a @return array<string, mixed> */
    private function pasar(array $a): array
    {
        $texto = static fn (string $clave, int $largo): string => is_scalar($a[$clave] ?? null) ? mb_substr(trim((string) $a[$clave]), 0, $largo) : '';
        $tipo = in_array($a['tipo'] ?? '', self::TIPOS_TRASPASO, true) ? (string) $a['tipo'] : 'otro';
        $mensaje = $texto('mensaje_cliente', 500);
        if ($mensaje === '' && $this->config['activo']) {
            $mensaje = match ($tipo) {
                'compra' => $this->config['mensaje_compra'],
                'sin_registro', 'sin_stock' => $this->config['mensaje_sin_resultado'],
                'mayor' => $this->config['mensaje_solo_menor'],
                default => '',
            };
        }

        $this->traspaso = [
            'motivo' => $texto('motivo', 200) ?: 'El asistente pidió ayuda',
            'mensaje_cliente' => $mensaje,
        ];
        $this->contexto['traspaso'] = array_filter([
            'motivo' => $this->traspaso['motivo'],
            'tipo' => $tipo,
            'producto' => $texto('producto', 200),
            'precio' => $texto('precio', 60),
            'tipo_venta' => in_array($a['tipo_venta'] ?? '', ['menor', 'mayor'], true) ? $a['tipo_venta'] : '',
            'cantidad' => isset($a['cantidad']) && is_numeric($a['cantidad']) && (int) $a['cantidad'] > 0 ? (string) (int) $a['cantidad'] : '',
            'fecha' => date('Y-m-d H:i:s'),
        ], static fn (string $v): bool => $v !== '');
        $this->registro[] = 'Pasa a un vendedor (' . $tipo . '): ' . $this->traspaso['motivo'];

        return ['ok' => true];
    }

    // ───────────── internos ─────────────

    /** @param array<string, string> $datos */
    private function registrarFaltante(string $campo, string $valor, array $datos): bool
    {
        if (! $this->config['registrar_faltantes']) {
            return false;
        }
        if ($this->idConversacion !== null) {
            $this->repositorio->registrarPendiente($this->idEmpresa, $this->idConversacion, $campo, $valor, $datos, $this->contexto['busca']);
        }
        $this->registro[] = 'Anotó ' . $valor . ' en «' . $this->config['nombre_faltantes'] . '»' . ($this->idConversacion === null ? ' (en la prueba no se guarda)' : '');

        return true;
    }

    /** @return array<string, string> */
    private function desconocida(string $nombre): array
    {
        return ['error' => "La herramienta «{$nombre}» no está disponible."];
    }

    /** @param array<string, string> $datos */
    private static function lista(array $datos): string
    {
        $partes = [];
        foreach ($datos as $clave => $valor) {
            $partes[] = "{$clave} {$valor}";
        }

        return $partes === [] ? 'sin datos' : implode(', ', $partes);
    }

    /**
     * @param array<string, mixed> $propiedades
     * @param list<string> $requeridos
     * @return array<string, mixed>
     */
    private static function funcion(string $nombre, string $descripcion, array $propiedades, array $requeridos): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $nombre,
                'description' => $descripcion,
                'parameters' => ['type' => 'object', 'properties' => (object) $propiedades, 'required' => $requeridos],
            ],
        ];
    }
}
