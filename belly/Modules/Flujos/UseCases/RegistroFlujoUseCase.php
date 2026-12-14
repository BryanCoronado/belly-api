<?php

namespace Belly\Flujos\UseCases;

use Belly\AgenteIa\Domain\ConfigHerramientas;
use Belly\AgenteIa\Domain\ContextoAtencion;
use Belly\Flujos\Domain\Texto;
use Belly\Flujos\Entities\FlujoEntity;
use Belly\Flujos\Entities\FlujoSesionEntity;
use Belly\Flujos\Models\FlujoModel;
use Belly\Flujos\Models\FlujoRegistroModel;
use Belly\Flujos\Models\FlujoSesionModel;

/** Historial de datos que el cliente respondió en un flujo. Cada fila es una foto y no se reescribe. */
class RegistroFlujoUseCase
{
    private const POR_PAGINA = 40;
    private const MAX_EXPORTAR = 5000;

    public function __construct(
        private ?FlujoRegistroModel $registros = null,
        private ?FlujoSesionModel $sesiones = null,
        private ?FlujoModel $flujos = null,
    ) {
        $this->registros = $registros ?? new FlujoRegistroModel();
        $this->sesiones = $sesiones ?? new FlujoSesionModel();
        $this->flujos = $flujos ?? new FlujoModel();
    }

    /** @param array<string, mixed> $mensaje mensaje tipo «registro» que arma el motor */
    public function archivar(int $idConversacion, array $mensaje): void
    {
        if ($idConversacion <= 0 || ! db_connect()->tableExists('flujo_registro')) {
            return;
        }

        $campos = $this->camposDe($mensaje['campos'] ?? []);
        $texto = trim((string) ($mensaje['texto'] ?? ''));
        if ($campos === [] && $texto === '') {
            return;
        }

        $sesion = $this->sesiones->where('id_conversacion', $idConversacion)->orderBy('id', 'DESC')->first();
        if (! $sesion instanceof FlujoSesionEntity) {
            return;
        }

        $idFlujo = (int) $sesion->id_flujo;
        $flujo = $this->flujos->withDeleted()->find($idFlujo);
        $cliente = $this->clienteDe($idConversacion);

        $this->registros->insert([
            'id_empresa' => (int) $sesion->id_empresa,
            'id_flujo' => $idFlujo > 0 ? $idFlujo : null,
            'id_conversacion' => $idConversacion,
            'nombre_flujo' => mb_substr($flujo instanceof FlujoEntity ? (string) $flujo->nombre : 'Flujo eliminado', 0, 120),
            'cliente_nombre' => mb_substr($cliente['nombre'], 0, 120),
            'telefono' => mb_substr($cliente['telefono'], 0, 30),
            'origen' => ($mensaje['origen'] ?? '') === 'formulario' ? 'formulario' : 'pregunta',
            'nodo' => mb_substr((string) ($mensaje['nodo'] ?? ''), 0, 40),
            'paso' => mb_substr(trim((string) ($mensaje['paso'] ?? '')), 0, 180),
            'campos' => json_encode($campos, JSON_UNESCAPED_UNICODE),
            'texto' => mb_substr($texto, 0, 4000),
        ]);
    }

    /**
     * Foto de lo que el asistente ya sabe del cliente. Si los datos no cambiaron, no inserta otra fila.
     *
     * @param array<string, mixed> $contexto
     * @param list<array<string, mixed>> $camposConfig
     */
    public function archivarAsistente(int $idEmpresa, int $idConversacion, string $nombreAgente, array $contexto, array $camposConfig, ?string $cuando = null): bool
    {
        $db = db_connect();
        if ($idEmpresa <= 0 || $idConversacion <= 0 || ! $db->tableExists('flujo_registro')) {
            return false;
        }

        $campos = $this->camposAsistente($contexto, $camposConfig);
        if ($campos === []) {
            return false;
        }

        $nodo = 'ia-' . substr(sha1((string) json_encode($campos, JSON_UNESCAPED_UNICODE)), 0, 20);
        $ya = $db->table('flujo_registro')
            ->where('id_empresa', $idEmpresa)
            ->where('id_conversacion', $idConversacion)
            ->where('nodo', $nodo)
            ->countAllResults();
        if ($ya > 0) {
            return false;
        }

        $cliente = $this->clienteDe($idConversacion);
        $texto = implode(' · ', array_map(static fn (array $c): string => $c['etiqueta'] . ': ' . $c['valor'], $campos));
        $fila = [
            'id_empresa' => $idEmpresa,
            'id_flujo' => null,
            'id_conversacion' => $idConversacion,
            'nombre_flujo' => mb_substr($nombreAgente !== '' ? $nombreAgente : 'Asistente', 0, 120),
            'cliente_nombre' => mb_substr($cliente['nombre'], 0, 120),
            'telefono' => mb_substr($cliente['telefono'], 0, 30),
            'origen' => 'asistente',
            'nodo' => $nodo,
            'paso' => 'Datos que recogió el asistente',
            'campos' => json_encode($campos, JSON_UNESCAPED_UNICODE),
            'texto' => mb_substr($texto, 0, 4000),
        ];
        if ($cuando !== null && $cuando !== '') {
            $fila['created_at'] = $cuando;
            $fila['updated_at'] = $cuando;
        }
        $db->table('flujo_registro')->insert($fila);

        return true;
    }

    /**
     * Pasa al historial lo que las sesiones ya tenían guardado.
     * Se puede correr varias veces: una sesión ya copiada no se vuelve a insertar.
     *
     * @return array{insertados: int, omitidos: int}
     */
    public function importarSesiones(): array
    {
        $db = db_connect();
        if (! $db->tableExists('flujo_registro') || ! $db->tableExists('flujo_sesion')) {
            return ['insertados' => 0, 'omitidos' => 0];
        }

        $sistema = ['fecha', 'hora', 'ultimo_mensaje', 'ultima_opcion', 'nombre', 'nombre_completo', 'telefono', 'asesor', 'formulario'];
        $filas = $db->table('flujo_sesion s')
            ->select('s.id, s.id_empresa, s.id_flujo, s.id_conversacion, s.variables, s.created_at, s.updated_at, f.nombre AS nombre_flujo, f.definicion, c.telefono, p.nombre, p.nombre_completo')
            ->join('flujo f', 'f.id = s.id_flujo', 'left')
            ->join('conversacion cv', 'cv.id = s.id_conversacion', 'left')
            ->join('cliente c', 'c.id = cv.id_cliente', 'left')
            ->join('cliente_perfil p', 'p.id_cliente = c.id AND p.deleted_at IS NULL', 'left')
            ->get()->getResultArray();

        $insertados = 0;
        $omitidos = 0;
        $vistos = [];
        foreach ($filas as $fila) {
            $idSesion = (int) ($fila['id'] ?? 0);
            if ($idSesion <= 0 || isset($vistos[$idSesion])) {
                continue;
            }
            $vistos[$idSesion] = true;
            $marca = 'sesion-' . $idSesion;
            $ya = $db->table('flujo_registro')->where('nodo', $marca)->countAllResults();
            if ($ya > 0) {
                $omitidos++;
                continue;
            }

            $variables = json_decode((string) ($fila['variables'] ?? ''), true);
            if (! is_array($variables)) {
                $omitidos++;
                continue;
            }
            $campos = [];
            $etiquetas = $this->etiquetasDeDefinicion((string) ($fila['definicion'] ?? ''));
            foreach ($variables as $clave => $valor) {
                $clave = (string) $clave;
                if (! is_scalar($valor) || trim((string) $valor) === '' || str_starts_with($clave, '_') || in_array($clave, $sistema, true)) {
                    continue;
                }
                $campos[] = [
                    'clave' => $clave,
                    'etiqueta' => $etiquetas[$clave] ?? ucfirst(str_replace('_', ' ', $clave)),
                    'valor' => mb_substr((string) $valor, 0, 500),
                ];
            }
            if ($campos === []) {
                $omitidos++;
                continue;
            }

            $completo = trim((string) ($fila['nombre_completo'] ?? ''));
            $nombre = trim((string) ($fila['nombre'] ?? ''));
            $cuando = (string) ($fila['updated_at'] ?: $fila['created_at'] ?: date('Y-m-d H:i:s'));
            $db->table('flujo_registro')->insert([
                'id_empresa' => (int) $fila['id_empresa'],
                'id_flujo' => (int) ($fila['id_flujo'] ?? 0) > 0 ? (int) $fila['id_flujo'] : null,
                'id_conversacion' => (int) ($fila['id_conversacion'] ?? 0) > 0 ? (int) $fila['id_conversacion'] : null,
                'nombre_flujo' => mb_substr((string) ($fila['nombre_flujo'] ?: 'Flujo'), 0, 120),
                'cliente_nombre' => mb_substr($completo !== '' ? $completo : $nombre, 0, 120),
                'telefono' => mb_substr((string) ($fila['telefono'] ?? ''), 0, 30),
                'origen' => 'formulario',
                'nodo' => $marca,
                'paso' => 'Datos ya recogidos',
                'campos' => json_encode($campos, JSON_UNESCAPED_UNICODE),
                'texto' => mb_substr(trim((string) ($variables['formulario'] ?? '')), 0, 4000),
                'created_at' => $cuando,
                'updated_at' => $cuando,
            ]);
            $insertados++;
        }

        return ['insertados' => $insertados, 'omitidos' => $omitidos];
    }

    /**
     * Copia lo que los asistentes ya tenían en el contexto del chat.
     * La misma foto no se inserta dos veces.
     *
     * @return array{insertados: int, omitidos: int}
     */
    public function importarSesionesIa(): array
    {
        $db = db_connect();
        if (! $db->tableExists('flujo_registro') || ! $db->tableExists('agente_ia_sesion') || ! $db->fieldExists('contexto', 'agente_ia_sesion')) {
            return ['insertados' => 0, 'omitidos' => 0];
        }

        $filas = $db->table('agente_ia_sesion s')
            ->select('s.id, s.id_empresa, s.id_conversacion, s.contexto, s.created_at, s.updated_at, a.nombre AS nombre_agente, a.herramientas')
            ->join('agente_ia a', 'a.id = s.id_agente', 'left')
            ->get()->getResultArray();

        $insertados = 0;
        $omitidos = 0;
        foreach ($filas as $fila) {
            $herramientas = json_decode((string) ($fila['herramientas'] ?? ''), true);
            $config = ConfigHerramientas::normalizar(is_array($herramientas) ? $herramientas : []);
            $contexto = ContextoAtencion::limpiar($fila['contexto'] ?? null);
            $mensajes = $db->table('mensaje')
                ->select('mensaje')
                ->where('id_conversacion', (int) $fila['id_conversacion'])
                ->where('contesta', 'bot')
                ->where('deleted_at', null)
                ->orderBy('id', 'ASC')
                ->get()->getResultArray();
            foreach ($mensajes as $mensaje) {
                $contexto = ContextoAtencion::anotarDesdeTexto($contexto, (string) ($mensaje['mensaje'] ?? ''));
            }
            $cuando = (string) ($fila['updated_at'] ?: $fila['created_at'] ?: '');
            $guardo = $this->archivarAsistente(
                (int) $fila['id_empresa'],
                (int) $fila['id_conversacion'],
                (string) ($fila['nombre_agente'] ?? 'Asistente'),
                $contexto,
                is_array($config['campos'] ?? null) ? $config['campos'] : [],
                $cuando !== '' ? $cuando : null
            );
            if ($guardo) {
                $insertados++;
            } else {
                $omitidos++;
            }
        }

        return ['insertados' => $insertados, 'omitidos' => $omitidos];
    }

    /**
     * @param array<string, mixed> $contexto
     * @param list<array<string, mixed>> $camposConfig
     * @return list<array{clave: string, etiqueta: string, valor: string}>
     */
    private function camposAsistente(array $contexto, array $camposConfig): array
    {
        $contexto = ContextoAtencion::limpiar($contexto);
        $etiquetas = [];
        foreach ($camposConfig as $campo) {
            if (! is_array($campo)) {
                continue;
            }
            $clave = (string) ($campo['clave'] ?? '');
            $etiqueta = trim((string) ($campo['etiqueta'] ?? ''));
            if ($clave !== '' && $etiqueta !== '') {
                $etiquetas[$clave] = $etiqueta;
            }
        }

        foreach (is_array($contexto['etiquetas'] ?? null) ? $contexto['etiquetas'] : [] as $clave => $etiqueta) {
            $clave = (string) $clave;
            $etiqueta = trim((string) $etiqueta);
            if ($clave !== '' && $etiqueta !== '' && ! isset($etiquetas[$clave])) {
                $etiquetas[$clave] = $etiqueta;
            }
        }

        $datos = is_array($contexto['datos'] ?? null) ? $contexto['datos'] : [];
        foreach (is_array($contexto['fotos'] ?? null) ? $contexto['fotos'] : [] as $foto) {
            if (! is_array($foto)) {
                continue;
            }
            foreach (is_array($foto['lectura'] ?? null) ? $foto['lectura'] : [] as $clave => $valor) {
                if (! isset($datos[$clave]) && is_scalar($valor) && trim((string) $valor) !== '') {
                    $datos[$clave] = (string) $valor;
                }
            }
        }

        $campos = [];
        foreach ($datos as $clave => $valor) {
            if (! is_scalar($valor) || trim((string) $valor) === '') {
                continue;
            }
            $clave = (string) $clave;
            $campos[] = [
                'clave' => mb_substr($clave, 0, 40),
                'etiqueta' => mb_substr($etiquetas[$clave] ?? ucfirst(str_replace('_', ' ', $clave)), 0, 120),
                'valor' => mb_substr(trim((string) $valor), 0, 500),
            ];
        }

        $busca = trim((string) ($contexto['busca'] ?? ''));
        if ($busca !== '') {
            $campos[] = ['clave' => 'busca', 'etiqueta' => 'Qué busca', 'valor' => mb_substr($busca, 0, 500)];
        }
        $pedido = is_array($contexto['traspaso'] ?? null) ? $contexto['traspaso'] : [];
        foreach (['producto' => 'Pedido', 'precio' => 'Precio', 'cantidad' => 'Cantidad', 'tipo_venta' => 'Tipo de venta'] as $clave => $etiqueta) {
            $valor = trim((string) ($pedido[$clave] ?? ''));
            if ($valor !== '') {
                $campos[] = ['clave' => 'pedido_' . $clave, 'etiqueta' => $etiqueta, 'valor' => mb_substr($valor, 0, 500)];
            }
        }

        usort($campos, static fn (array $a, array $b): int => strcmp($a['clave'], $b['clave']));

        return $campos;
    }

    /**
     * @param array<string, mixed> $filtros
     * @return array{registros: list<array<string, mixed>>, total: int, pagina: int}
     */
    public function listar(array $filtros): array
    {
        $pagina = max(1, (int) ($filtros['pagina'] ?? 1));
        $this->aplicarFiltros($filtros);
        $total = $this->registros->countAllResults(false);
        $filas = $this->registros
            ->orderBy('id', 'DESC')
            ->findAll(self::POR_PAGINA, ($pagina - 1) * self::POR_PAGINA);

        return [
            'registros' => array_map($this->aLista(...), is_array($filas) ? $filas : []),
            'total' => $total,
            'pagina' => $pagina,
        ];
    }

    /** @param array<string, mixed> $filtros @return array{csv: string, nombre: string} */
    public function exportar(array $filtros): array
    {
        $this->aplicarFiltros($filtros);
        $filas = $this->registros->orderBy('id', 'ASC')->findAll(self::MAX_EXPORTAR);

        return [
            'csv' => $this->csv(is_array($filas) ? $filas : []),
            'nombre' => 'registros-flujos-' . date('Y-m-d') . '.csv',
        ];
    }

    /** @param array<string, mixed> $filtros */
    private function aplicarFiltros(array $filtros): void
    {
        $idFlujo = (int) ($filtros['flujo'] ?? 0);
        if ($idFlujo > 0) {
            $this->registros->where('id_flujo', $idFlujo);
        }
        $q = trim((string) ($filtros['q'] ?? ''));
        if ($q !== '') {
            $this->registros->groupStart()
                ->like('cliente_nombre', $q)
                ->orLike('telefono', $q)
                ->orLike('nombre_flujo', $q)
                ->orLike('texto', $q)
                ->orLike('campos', $q)
                ->groupEnd();
        }
    }

    /** @return array<string, string> */
    private function etiquetasDeDefinicion(string $definicion): array
    {
        $datos = json_decode($definicion, true);
        if (! is_array($datos)) {
            return [];
        }
        $mapa = [];
        foreach (is_array($datos['nodos'] ?? null) ? $datos['nodos'] : [] as $nodo) {
            if (! is_array($nodo)) {
                continue;
            }
            $info = is_array($nodo['datos'] ?? null) ? $nodo['datos'] : [];
            if (($nodo['tipo'] ?? '') === 'pregunta') {
                $clave = Texto::nombreVariable((string) ($info['variable'] ?? ''));
                $etiqueta = trim((string) ($info['texto'] ?? ''));
                if ($clave !== '') {
                    $mapa[$clave] = $etiqueta !== '' ? mb_substr($etiqueta, 0, 120) : $clave;
                }
            }
            if (($nodo['tipo'] ?? '') === 'formulario') {
                foreach (is_array($info['campos'] ?? null) ? $info['campos'] : [] as $campo) {
                    if (! is_array($campo)) {
                        continue;
                    }
                    $clave = Texto::nombreVariable((string) ($campo['variable'] ?? ''));
                    $etiqueta = trim((string) ($campo['etiqueta'] ?? ''));
                    if ($clave !== '') {
                        $mapa[$clave] = $etiqueta !== '' ? mb_substr($etiqueta, 0, 120) : $clave;
                    }
                }
            }
        }

        return $mapa;
    }

    /** @param list<mixed> $campos @return list<array{clave: string, etiqueta: string, valor: string}> */
    private function camposDe(mixed $campos): array
    {
        $limpios = [];
        foreach (is_array($campos) ? $campos : [] as $campo) {
            if (! is_array($campo)) {
                continue;
            }
            $valor = trim((string) ($campo['valor'] ?? ''));
            $clave = trim((string) ($campo['clave'] ?? ''));
            if ($valor === '' || $clave === '') {
                continue;
            }
            $etiqueta = trim((string) ($campo['etiqueta'] ?? ''));
            $limpios[] = [
                'clave' => mb_substr($clave, 0, 40),
                'etiqueta' => mb_substr($etiqueta !== '' ? $etiqueta : $clave, 0, 120),
                'valor' => mb_substr($valor, 0, 500),
            ];
        }

        return $limpios;
    }

    /** @return array{nombre: string, telefono: string} */
    private function clienteDe(int $idConversacion): array
    {
        $fila = db_connect()->table('conversacion cv')
            ->select('c.telefono, p.nombre, p.nombre_completo')
            ->join('cliente c', 'c.id = cv.id_cliente')
            ->join('cliente_perfil p', 'p.id_cliente = c.id AND p.deleted_at IS NULL', 'left')
            ->where('cv.id', $idConversacion)
            ->get()->getRowArray() ?: [];

        $completo = trim((string) ($fila['nombre_completo'] ?? ''));
        $nombre = trim((string) ($fila['nombre'] ?? ''));

        return [
            'nombre' => $completo !== '' ? $completo : $nombre,
            'telefono' => (string) ($fila['telefono'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $fila */
    private function aLista(array $fila): array
    {
        $campos = json_decode((string) ($fila['campos'] ?? ''), true);

        return [
            'id' => (int) $fila['id'],
            'id_conversacion' => isset($fila['id_conversacion']) ? (int) $fila['id_conversacion'] : null,
            'nombre_flujo' => (string) ($fila['nombre_flujo'] ?? ''),
            'cliente_nombre' => (string) ($fila['cliente_nombre'] ?? ''),
            'telefono' => (string) ($fila['telefono'] ?? ''),
            'origen' => (string) ($fila['origen'] ?? 'pregunta'),
            'paso' => (string) ($fila['paso'] ?? ''),
            'campos' => is_array($campos) ? $campos : [],
            'texto' => (string) ($fila['texto'] ?? ''),
            'creado' => (string) ($fila['created_at'] ?? ''),
        ];
    }

    /** @param list<array<string, mixed>> $filas */
    private function csv(array $filas): string
    {
        $columnas = [];
        $listas = [];
        foreach ($filas as $fila) {
            $campos = json_decode((string) ($fila['campos'] ?? ''), true);
            $porTitulo = [];
            foreach (is_array($campos) ? $campos : [] as $campo) {
                if (! is_array($campo)) {
                    continue;
                }
                $titulo = trim((string) ($campo['etiqueta'] ?? ''));
                if ($titulo === '') {
                    $titulo = (string) ($campo['clave'] ?? 'Dato');
                }
                if (array_key_exists($titulo, $porTitulo)) {
                    $titulo .= ' (' . (string) ($campo['clave'] ?? '') . ')';
                }
                $porTitulo[$titulo] = (string) ($campo['valor'] ?? '');
                if (! in_array($titulo, $columnas, true)) {
                    $columnas[] = $titulo;
                }
            }
            $listas[] = ['fila' => $fila, 'valores' => $porTitulo];
        }

        $salida = fopen('php://temp', 'r+');
        fwrite($salida, "\xEF\xBB\xBF");
        fputcsv($salida, array_merge(['Fecha', 'Flujo', 'Cliente', 'Teléfono', 'Paso', 'Respuesta completa'], $columnas), ';', '"', '\\');
        foreach ($listas as $item) {
            $fila = $item['fila'];
            $linea = [
                $this->fecha((string) ($fila['created_at'] ?? '')),
                (string) ($fila['nombre_flujo'] ?? ''),
                (string) ($fila['cliente_nombre'] ?? ''),
                (string) ($fila['telefono'] ?? ''),
                (string) ($fila['paso'] ?? ''),
                (string) ($fila['texto'] ?? ''),
            ];
            foreach ($columnas as $titulo) {
                $linea[] = $item['valores'][$titulo] ?? '';
            }
            fputcsv($salida, array_map($this->celda(...), $linea), ';', '"', '\\');
        }
        rewind($salida);
        $csv = stream_get_contents($salida);
        fclose($salida);

        return $csv === false ? '' : $csv;
    }

    private function fecha(string $valor): string
    {
        $tiempo = strtotime($valor);

        return $tiempo ? date('d/m/Y H:i', $tiempo) : $valor;
    }

    private function celda(string $valor): string
    {
        $valor = str_replace(["\r\n", "\r", "\n"], ' ', $valor);

        return preg_match('/^[=+\-@]/', $valor) === 1 ? "'" . $valor : $valor;
    }
}
