<?php

namespace Belly\AgenteIa\Services;

use Belly\AgenteIa\Domain\ConfigHerramientas;

/** Datos de los agentes de IA. Siempre recibe la empresa de forma explícita (también sirve desde el webhook). */
class AgenteRepositorio
{
    // ───────────── conexión con OpenAI ─────────────

    /** @return array{api_key: string, pista: string, verificada_at: ?string, id?: int, nombre?: string}|null */
    public function conexion(int $idEmpresa): ?array
    {
        if (db_connect()->tableExists('ia_llave')) {
            $fila = db_connect()->table('ia_llave')->where('id_empresa', $idEmpresa)->orderBy('id', 'ASC')->get(1)->getRowArray();
            if ($fila !== null) {
                return $this->descifrarLlave($idEmpresa, $fila);
            }
        }

        $fila = db_connect()->table('ia_conexion')->where('id_empresa', $idEmpresa)->get()->getRowArray();
        if ($fila === null) {
            return null;
        }

        return $this->descifrarLlave($idEmpresa, $fila);
    }

    /** Llave concreta del asistente, o la primera de la empresa si no eligió una. */
    public function conexionDeAgente(int $idEmpresa, array $agente): ?array
    {
        $idLlave = (int) ($agente['id_llave'] ?? 0);
        if ($idLlave > 0 && db_connect()->tableExists('ia_llave')) {
            $fila = db_connect()->table('ia_llave')->where('id_empresa', $idEmpresa)->where('id', $idLlave)->get()->getRowArray();
            if ($fila !== null) {
                return $this->descifrarLlave($idEmpresa, $fila);
            }
        }

        return $this->conexion($idEmpresa);
    }

    /** @return list<array{id: int, nombre: string, pista: string, verificada_at: ?string}> */
    public function llaves(int $idEmpresa): array
    {
        if (! db_connect()->tableExists('ia_llave')) {
            $una = $this->conexion($idEmpresa);

            return $una === null ? [] : [[
                'id' => 0,
                'nombre' => 'Principal',
                'pista' => (string) $una['pista'],
                'verificada_at' => $una['verificada_at'],
            ]];
        }

        $filas = db_connect()->table('ia_llave')
            ->select('id, nombre, pista, verificada_at')
            ->where('id_empresa', $idEmpresa)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $f): array => [
            'id' => (int) $f['id'],
            'nombre' => (string) $f['nombre'],
            'pista' => (string) $f['pista'],
            'verificada_at' => $f['verificada_at'],
        ], $filas);
    }

    public function crearLlave(int $idEmpresa, string $nombre, string $apiKey, string $pista): int
    {
        $datos = [
            'nombre' => $nombre,
            'api_key' => base64_encode(service('encrypter')->encrypt($apiKey)),
            'pista' => $pista,
            'verificada_at' => date('Y-m-d H:i:s'),
        ];
        db_connect()->table('ia_llave')->insert($datos + ['id_empresa' => $idEmpresa]);
        $id = (int) db_connect()->insertID();
        $this->espejarPrimeraEnConexion($idEmpresa);

        return $id;
    }

    public function eliminarLlave(int $idEmpresa, int $id): void
    {
        db_connect()->table('ia_llave')->where('id_empresa', $idEmpresa)->where('id', $id)->delete();
        if (db_connect()->fieldExists('id_llave', 'agente_ia')) {
            db_connect()->table('agente_ia')->where('id_empresa', $idEmpresa)->where('id_llave', $id)->update(['id_llave' => null]);
        }
        $this->espejarPrimeraEnConexion($idEmpresa);
    }

    public function guardarConexion(int $idEmpresa, string $apiKey, string $pista): void
    {
        $datos = [
            'api_key' => base64_encode(service('encrypter')->encrypt($apiKey)),
            'pista' => $pista,
            'verificada_at' => date('Y-m-d H:i:s'),
        ];
        if (db_connect()->table('ia_conexion')->where('id_empresa', $idEmpresa)->countAllResults() > 0) {
            db_connect()->table('ia_conexion')->where('id_empresa', $idEmpresa)->update($datos + ['updated_at' => date('Y-m-d H:i:s')]);

            return;
        }
        db_connect()->table('ia_conexion')->insert($datos + ['id_empresa' => $idEmpresa, 'proveedor' => 'openai']);
    }

    public function eliminarConexion(int $idEmpresa): void
    {
        if (db_connect()->tableExists('ia_llave')) {
            db_connect()->table('ia_llave')->where('id_empresa', $idEmpresa)->delete();
        }
        if (db_connect()->fieldExists('id_llave', 'agente_ia')) {
            db_connect()->table('agente_ia')->where('id_empresa', $idEmpresa)->update(['id_llave' => null]);
        }
        db_connect()->table('ia_conexion')->where('id_empresa', $idEmpresa)->delete();
    }

    /** @param array<string, mixed> $fila @return array{api_key: string, pista: string, verificada_at: ?string, id: int, nombre: string}|null */
    private function descifrarLlave(int $idEmpresa, array $fila): ?array
    {
        try {
            $llave = service('encrypter')->decrypt(base64_decode((string) $fila['api_key'], true) ?: '');
        } catch (\Throwable $e) {
            log_message('error', '[IA] No se pudo leer la llave de la empresa ' . $idEmpresa . ': ' . $e->getMessage());

            return null;
        }

        return [
            'id' => (int) ($fila['id'] ?? 0),
            'nombre' => (string) ($fila['nombre'] ?? 'Principal'),
            'api_key' => $llave,
            'pista' => (string) $fila['pista'],
            'verificada_at' => $fila['verificada_at'] ?? null,
        ];
    }

    /** La primera llave sigue en ia_conexion para código que aún la lee ahí. */
    private function espejarPrimeraEnConexion(int $idEmpresa): void
    {
        $primera = db_connect()->table('ia_llave')->where('id_empresa', $idEmpresa)->orderBy('id', 'ASC')->get(1)->getRowArray();
        if ($primera === null) {
            db_connect()->table('ia_conexion')->where('id_empresa', $idEmpresa)->delete();

            return;
        }
        $datos = [
            'api_key' => $primera['api_key'],
            'pista' => $primera['pista'],
            'verificada_at' => $primera['verificada_at'],
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if (db_connect()->table('ia_conexion')->where('id_empresa', $idEmpresa)->countAllResults() > 0) {
            db_connect()->table('ia_conexion')->where('id_empresa', $idEmpresa)->update($datos);

            return;
        }
        db_connect()->table('ia_conexion')->insert($datos + ['id_empresa' => $idEmpresa, 'proveedor' => 'openai']);
    }

    // ───────────── agentes ─────────────

    /** @return list<array<string, mixed>> */
    public function agentes(int $idEmpresa): array
    {
        $filas = db_connect()->table('agente_ia')
            ->where('id_empresa', $idEmpresa)->where('deleted_at', null)
            ->orderBy('nombre', 'ASC')->get()->getResultArray();

        return array_map(fn (array $f): array => $this->aArray($f), $filas);
    }

    /** @return array<string, mixed>|null */
    public function agente(int $idEmpresa, int $id): ?array
    {
        $fila = db_connect()->table('agente_ia')
            ->where('id_empresa', $idEmpresa)->where('id', $id)->where('deleted_at', null)
            ->get()->getRowArray();

        return $fila === null ? null : $this->aArray($fila);
    }

    /** @param array<string, mixed> $datos */
    public function insertarAgente(int $idEmpresa, array $datos): int
    {
        db_connect()->table('agente_ia')->insert($this->columnas($datos) + ['id_empresa' => $idEmpresa]);

        return (int) db_connect()->insertID();
    }

    /** @param array<string, mixed> $datos */
    public function actualizarAgente(int $idEmpresa, int $id, array $datos): void
    {
        db_connect()->table('agente_ia')
            ->where('id_empresa', $idEmpresa)->where('id', $id)->where('deleted_at', null)
            ->update($this->columnas($datos) + ['updated_at' => date('Y-m-d H:i:s')]);
    }

    public function eliminarAgente(int $idEmpresa, int $id): void
    {
        db_connect()->table('agente_ia')->where('id_empresa', $idEmpresa)->where('id', $id)->update(['deleted_at' => date('Y-m-d H:i:s'), 'activo' => 0]);
        db_connect()->table('agente_ia_sesion')->where('id_agente', $id)->where('estado', 'activa')->update(['estado' => 'terminada', 'updated_at' => date('Y-m-d H:i:s')]);
    }

    // ───────────── conocimiento ─────────────

    /** @return list<array{id:int, titulo:string, contenido:string, actualizado:?string}> */
    public function conocimiento(int $idAgente): array
    {
        $filas = db_connect()->table('agente_ia_conocimiento')
            ->where('id_agente', $idAgente)->where('deleted_at', null)
            ->orderBy('id', 'ASC')->get()->getResultArray();

        return array_map(static fn (array $f): array => [
            'id' => (int) $f['id'],
            'titulo' => (string) $f['titulo'],
            'contenido' => (string) $f['contenido'],
            'actualizado' => $f['updated_at'] ?? $f['created_at'],
        ], $filas);
    }

    public function insertarConocimiento(int $idAgente, string $titulo, string $contenido): int
    {
        db_connect()->table('agente_ia_conocimiento')->insert(['id_agente' => $idAgente, 'titulo' => $titulo, 'contenido' => $contenido]);

        return (int) db_connect()->insertID();
    }

    public function actualizarConocimiento(int $idAgente, int $id, string $titulo, string $contenido): bool
    {
        db_connect()->table('agente_ia_conocimiento')
            ->where('id_agente', $idAgente)->where('id', $id)->where('deleted_at', null)
            ->update(['titulo' => $titulo, 'contenido' => $contenido, 'updated_at' => date('Y-m-d H:i:s')]);

        return db_connect()->affectedRows() > 0;
    }

    public function eliminarConocimiento(int $idAgente, int $id): void
    {
        db_connect()->table('agente_ia_conocimiento')
            ->where('id_agente', $idAgente)->where('id', $id)
            ->update(['deleted_at' => date('Y-m-d H:i:s')]);
    }

    // ───────────── sesiones de atención ─────────────

    /** @return array<string, mixed>|null */
    public function sesionActiva(int $idConversacion): ?array
    {
        return db_connect()->table('agente_ia_sesion')
            ->where('id_conversacion', $idConversacion)->where('estado', 'activa')
            ->orderBy('id', 'DESC')->get(1)->getRowArray();
    }

    /**
     * Sesiones IA activas para un lote de conversaciones (listado de chats).
     *
     * @param list<int> $idsConversacion
     *
     * @return array<int, array{id_agente: int, agente_nombre: string}>
     */
    public function sesionesActivasPorConversaciones(array $idsConversacion): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsConversacion), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $filas = db_connect()->table('agente_ia_sesion s')
            ->select('s.id_conversacion, s.id_agente, a.nombre AS agente_nombre, a.color AS agente_color')
            ->join('agente_ia a', 'a.id = s.id_agente', 'left')
            ->whereIn('s.id_conversacion', $ids)
            ->where('s.estado', 'activa')
            ->get()
            ->getResultArray();

        $mapa = [];
        foreach ($filas as $fila) {
            $idConv = (int) ($fila['id_conversacion'] ?? 0);
            if ($idConv <= 0 || isset($mapa[$idConv])) {
                continue;
            }
            $mapa[$idConv] = [
                'id_agente' => (int) ($fila['id_agente'] ?? 0),
                'agente_nombre' => trim((string) ($fila['agente_nombre'] ?? '')),
                'agente_color' => trim((string) ($fila['agente_color'] ?? '')) ?: '#c026d3',
            ];
        }

        return $mapa;
    }

    public function crearSesion(int $idEmpresa, int $idConversacion, int $idAgente, ?string $nodo): void
    {
        db_connect()->table('agente_ia_sesion')->insert([
            'id_empresa' => $idEmpresa,
            'id_conversacion' => $idConversacion,
            'id_agente' => $idAgente,
            'nodo_reparto' => $nodo,
            'estado' => 'activa',
        ]);
    }

    /** @param array<string, mixed> $datos */
    public function actualizarSesion(int $id, array $datos): void
    {
        db_connect()->table('agente_ia_sesion')->where('id', $id)->update($datos + ['updated_at' => date('Y-m-d H:i:s')]);
    }

    public function terminarSesiones(int $idConversacion, string $estado, ?string $motivo = null): void
    {
        db_connect()->table('agente_ia_sesion')
            ->where('id_conversacion', $idConversacion)->where('estado', 'activa')
            ->update(['estado' => $estado, 'motivo_traspaso' => $motivo, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /** Última atención con asistente de la conversación (activa o ya derivada), para el resumen que ve el vendedor. @return array<string, mixed>|null */
    public function ultimaSesion(int $idEmpresa, int $idConversacion): ?array
    {
        return db_connect()->table('agente_ia_sesion s')
            ->select('s.*, a.nombre AS agente, a.herramientas')
            ->join('agente_ia a', 'a.id = s.id_agente', 'left')
            ->where('s.id_empresa', $idEmpresa)->where('s.id_conversacion', $idConversacion)
            ->orderBy('s.id', 'DESC')->get(1)->getRowArray();
    }

    /** @return array<int, int> id_agente => chats atendidos hoy */
    public function atendidosHoy(int $idEmpresa): array
    {
        $filas = db_connect()->table('agente_ia_sesion')
            ->select('id_agente, COUNT(*) AS total')
            ->where('id_empresa', $idEmpresa)->where('DATE(created_at) = CURDATE()', null, false)
            ->groupBy('id_agente')->get()->getResultArray();

        return array_column(array_map(static fn (array $f): array => ['id' => (int) $f['id_agente'], 't' => (int) $f['total']], $filas), 't', 'id');
    }

    // ───────────── contexto de la conversación ─────────────

    /** Últimos mensajes del chat, del más viejo al más nuevo. @return list<array{id:int, contesta:string, mensaje:string, media_type:?string, media_path:?string}> */
    public function historial(int $idConversacion, int $limite): array
    {
        $filas = db_connect()->table('mensaje')
            ->select('id, contesta, mensaje, media_type, media_path')
            ->where('id_conversacion', $idConversacion)->where('deleted_at', null)
            ->orderBy('id', 'DESC')->limit($limite)->get()->getResultArray();

        return array_reverse($filas);
    }

    /** Productos activos como texto simple para la IA. */
    public function catalogoTexto(int $idEmpresa): string
    {
        $filas = db_connect()->table('producto p')
            ->select('p.nombre, p.descripcion, p.codigo, p.precio, p.moneda, p.unidad, p.detalles, f.nombre AS familia')
            ->join('familia_producto f', 'f.id = p.id_familia AND f.deleted_at IS NULL', 'left')
            ->where('p.id_empresa', $idEmpresa)->where('p.activo', 1)->where('p.deleted_at', null)
            ->orderBy('f.orden', 'ASC')->orderBy('p.nombre', 'ASC')->limit(300)
            ->get()->getResultArray();

        $lineas = [];
        foreach ($filas as $f) {
            $precio = $f['precio'] === null ? 'a consultar' : $f['moneda'] . ' ' . number_format((float) $f['precio'], 2, '.', '') . ($f['unidad'] ? ' por ' . $f['unidad'] : '');
            $extra = [];
            foreach ((array) json_decode((string) ($f['detalles'] ?? '[]'), true) as $d) {
                if (is_array($d) && ($d['nombre'] ?? '') !== '') {
                    $extra[] = $d['nombre'] . ': ' . ($d['valor'] ?? '');
                }
            }
            $lineas[] = '- ' . ($f['familia'] ? '[' . $f['familia'] . '] ' : '') . $f['nombre'] . ' — ' . $precio
                . ($f['descripcion'] ? '. ' . $f['descripcion'] : '')
                . ($extra !== [] ? ' (' . implode('; ', $extra) . ')' : '');
        }

        return implode("\n", $lineas);
    }

    public function nombreEmpresa(int $idEmpresa): string
    {
        $fila = db_connect()->table('empresa')->where('id', $idEmpresa)->get()->getRowArray();

        return trim((string) ($fila['nombre'] ?? $fila['razon_social'] ?? '')) ?: 'nuestra empresa';
    }

    public function nombreCliente(int $idConversacion): ?string
    {
        $fila = db_connect()->table('conversacion cv')
            ->select('p.nombre, p.nombre_completo')
            ->join('cliente_perfil p', 'p.id_cliente = cv.id_cliente AND p.deleted_at IS NULL', 'left')
            ->where('cv.id', $idConversacion)->get()->getRowArray();

        $nombre = trim((string) ($fila['nombre'] ?? '')) ?: trim((string) ($fila['nombre_completo'] ?? ''));

        return $nombre !== '' ? $nombre : null;
    }

    /**
     * Usuario «Asistente IA» de la empresa: figura como dueño del chat mientras lo atiende la IA.
     * No puede iniciar sesión (cuenta bloqueada y contraseña al azar) ni recibe chats por reparto (es_bot).
     */
    public function usuarioAsistente(int $idEmpresa): int
    {
        $db = db_connect();
        $usuario = 'asistente.ia';
        $fila = $db->table('usuario')->select('id')->where('id_empresa', $idEmpresa)->where('usuario', $usuario)->get()->getRowArray();
        if ($fila !== null) {
            return (int) $fila['id'];
        }

        $db->table('usuario')->insert([
            'id_empresa' => $idEmpresa,
            'usuario' => $usuario,
            'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'id_estado_usuario' => 1,
            'activo' => 1,
            'cuenta_bloqueada' => 1,
            'es_bot' => 1,
            'sudo' => 0,
        ]);
        $id = (int) $db->insertID();
        $db->table('usuario_perfil')->insert(['id_usuario' => $id, 'nombres' => 'Asistente', 'apellidos' => 'IA']);

        return $id;
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function aArray(array $f): array
    {
        $palabras = json_decode((string) ($f['palabras_traspaso'] ?? '[]'), true);

        return [
            'id' => (int) $f['id'],
            'nombre' => (string) $f['nombre'],
            'color' => (string) ($f['color'] ?? '#c026d3'),
            'id_llave' => isset($f['id_llave']) && $f['id_llave'] !== null ? (int) $f['id_llave'] : null,
            'activo' => (int) $f['activo'] === 1,
            'modelo' => (string) $f['modelo'],
            'instrucciones' => (string) ($f['instrucciones'] ?? ''),
            'tono' => (string) $f['tono'],
            'usar_catalogo' => (int) $f['usar_catalogo'] === 1,
            'max_respuestas' => (int) $f['max_respuestas'],
            'palabras_traspaso' => is_array($palabras) ? array_values($palabras) : [],
            'mensaje_traspaso' => (string) ($f['mensaje_traspaso'] ?? ''),
            'temperatura' => (float) $f['temperatura'],
            'herramientas' => ConfigHerramientas::normalizar($f['herramientas'] ?? null),
        ];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function columnas(array $d): array
    {
        $columnas = [
            'nombre' => $d['nombre'],
            'activo' => $d['activo'] ? 1 : 0,
            'modelo' => $d['modelo'],
            'instrucciones' => $d['instrucciones'],
            'tono' => $d['tono'],
            'usar_catalogo' => $d['usar_catalogo'] ? 1 : 0,
            'max_respuestas' => $d['max_respuestas'],
            'palabras_traspaso' => json_encode($d['palabras_traspaso'], JSON_UNESCAPED_UNICODE),
            'mensaje_traspaso' => $d['mensaje_traspaso'],
            'temperatura' => $d['temperatura'],
            'herramientas' => json_encode($d['herramientas'], JSON_UNESCAPED_UNICODE),
        ];
        if (db_connect()->fieldExists('color', 'agente_ia')) {
            $columnas['color'] = $d['color'] ?? '#c026d3';
        }
        if (db_connect()->fieldExists('id_llave', 'agente_ia')) {
            $columnas['id_llave'] = $d['id_llave'] ?? null;
        }

        return $columnas;
    }
}
