<?php

namespace Belly\AgenteIa\Services;

/** Datos que usan las herramientas del asistente. Siempre recibe la empresa de forma explícita (también sirve desde el webhook). */
class RepositorioHerramientas
{
    public const POR_PAGINA = 50;

    // ───────────── base de referencias ─────────────

    /** @return array<string, string>|null datos del registro */
    public function referencia(int $idEmpresa, string $campo, string $valor): ?array
    {
        $fila = db_connect()->table('ia_referencia')
            ->where('id_empresa', $idEmpresa)->where('campo', $campo)->where('valor', $valor)
            ->get(1)->getRowArray();

        return $fila === null ? null : $this->datos($fila['datos']);
    }

    /** Primer registro cuyo valor empieza igual (el VIN comparte los primeros 10 caracteres entre vehículos del mismo modelo). @return array<string, string>|null */
    public function referenciaPorPrefijo(int $idEmpresa, string $campo, string $prefijo): ?array
    {
        $fila = db_connect()->table('ia_referencia')
            ->where('id_empresa', $idEmpresa)->where('campo', $campo)
            ->like('valor', $prefijo, 'after', null, true)
            ->orderBy('id', 'ASC')->get(1)->getRowArray();

        return $fila === null ? null : $this->datos($fila['datos']);
    }

    /** @param array<string, string> $datos @return bool true si era nuevo */
    public function guardarReferencia(int $idEmpresa, string $campo, string $valor, array $datos): bool
    {
        $tabla = db_connect()->table('ia_referencia');
        $existe = $tabla->select('id')->where('id_empresa', $idEmpresa)->where('campo', $campo)->where('valor', $valor)->get(1)->getRowArray();
        $json = json_encode($datos, JSON_UNESCAPED_UNICODE);
        if ($existe !== null) {
            db_connect()->table('ia_referencia')->where('id', $existe['id'])->update(['datos' => $json, 'updated_at' => date('Y-m-d H:i:s')]);

            return false;
        }
        db_connect()->table('ia_referencia')->insert(['id_empresa' => $idEmpresa, 'campo' => $campo, 'valor' => $valor, 'datos' => $json]);

        return true;
    }

    /** @return array{filas: list<array<string, mixed>>, total: int} */
    public function listarReferencias(int $idEmpresa, string $busqueda, int $pagina): array
    {
        $consulta = static function () use ($idEmpresa, $busqueda) {
            $q = db_connect()->table('ia_referencia')->where('id_empresa', $idEmpresa);
            if ($busqueda !== '') {
                $q->groupStart()->like('valor', $busqueda)->orLike('datos', $busqueda)->groupEnd();
            }

            return $q;
        };
        $total = $consulta()->countAllResults();
        $filas = $consulta()->orderBy('id', 'DESC')->limit(self::POR_PAGINA, max(0, $pagina - 1) * self::POR_PAGINA)->get()->getResultArray();

        return [
            'filas' => array_map(fn (array $f): array => [
                'id' => (int) $f['id'],
                'campo' => (string) $f['campo'],
                'valor' => (string) $f['valor'],
                'datos' => $this->datos($f['datos']),
                'actualizado' => $f['updated_at'] ?? $f['created_at'],
            ], $filas),
            'total' => $total,
        ];
    }

    public function eliminarReferencia(int $idEmpresa, int $id): void
    {
        db_connect()->table('ia_referencia')->where('id_empresa', $idEmpresa)->where('id', $id)->delete();
    }

    // ───────────── pendientes por registrar ─────────────

    /** @param array<string, string> $datos */
    public function registrarPendiente(int $idEmpresa, ?int $idConversacion, string $campo, string $valor, array $datos, ?string $busca): void
    {
        $cliente = $idConversacion !== null ? $this->cliente($idConversacion) : ['nombre' => null, 'telefono' => null];
        $existe = db_connect()->table('ia_pendiente')->select('id, busca')
            ->where('id_empresa', $idEmpresa)->where('campo', $campo)->where('valor', $valor)->where('estado', 'pendiente')
            ->get(1)->getRowArray();
        $fila = [
            'id_conversacion' => $idConversacion,
            'telefono' => $cliente['telefono'],
            'cliente' => $cliente['nombre'] !== null ? mb_substr($cliente['nombre'], 0, 120) : null,
            'datos' => json_encode($datos, JSON_UNESCAPED_UNICODE),
        ];
        if ($busca !== null && $busca !== '') {
            $fila['busca'] = mb_substr($busca, 0, 255);
        }
        if ($existe !== null) {
            db_connect()->table('ia_pendiente')->where('id', $existe['id'])->update($fila + ['updated_at' => date('Y-m-d H:i:s')]);

            return;
        }
        db_connect()->table('ia_pendiente')->insert($fila + ['id_empresa' => $idEmpresa, 'campo' => $campo, 'valor' => $valor, 'estado' => 'pendiente']);
    }

    /** Lo que buscaba el cliente, en el pendiente que se abrió en su chat. */
    public function anotarBusqueda(int $idConversacion, string $busca): void
    {
        $fila = db_connect()->table('ia_pendiente')->select('id')
            ->where('id_conversacion', $idConversacion)->where('estado', 'pendiente')
            ->orderBy('id', 'DESC')->get(1)->getRowArray();
        if ($fila !== null) {
            db_connect()->table('ia_pendiente')->where('id', $fila['id'])->update(['busca' => mb_substr($busca, 0, 255), 'updated_at' => date('Y-m-d H:i:s')]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function listarPendientes(int $idEmpresa, string $estado): array
    {
        $filas = db_connect()->table('ia_pendiente')
            ->where('id_empresa', $idEmpresa)->where('estado', $estado)
            ->orderBy('id', 'DESC')->limit(1000)->get()->getResultArray();

        return array_map(fn (array $f): array => $this->pendienteArray($f), $filas);
    }

    /** @return array<string, mixed>|null */
    public function pendiente(int $idEmpresa, int $id): ?array
    {
        $fila = db_connect()->table('ia_pendiente')->where('id_empresa', $idEmpresa)->where('id', $id)->get(1)->getRowArray();

        return $fila === null ? null : $this->pendienteArray($fila);
    }

    public function cambiarPendiente(int $idEmpresa, int $id, string $estado): void
    {
        db_connect()->table('ia_pendiente')->where('id_empresa', $idEmpresa)->where('id', $id)
            ->update(['estado' => $estado, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    public function contarPendientes(int $idEmpresa): int
    {
        return db_connect()->table('ia_pendiente')->where('id_empresa', $idEmpresa)->where('estado', 'pendiente')->countAllResults();
    }

    // ───────────── catálogo ─────────────

    /**
     * Productos activos que contienen alguna de las palabras (en nombre, código, marca, equivalentes, descripción o familia).
     * Sin palabras trae los primeros del catálogo (para filtrar solo por «aplica a»).
     *
     * @param list<string> $palabras
     * @return list<array<string, mixed>>
     */
    public function productos(int $idEmpresa, array $palabras, int $limite): array
    {
        $q = db_connect()->table('producto p')
            ->select('p.id, p.nombre, p.descripcion, p.codigo, p.marca, p.precio, p.precio_oferta, p.moneda, p.unidad, p.imagen_url, p.imagenes, p.detalles, p.disponibilidad, p.stock, p.vende_mayor, p.precio_mayor, p.mayor_desde, p.equivalentes, p.aplica_a, f.nombre AS familia')
            ->join('familia_producto f', 'f.id = p.id_familia AND f.deleted_at IS NULL', 'left')
            ->where('p.id_empresa', $idEmpresa)->where('p.activo', 1)->where('p.deleted_at', null);
        if ($palabras !== []) {
            $q->groupStart();
            foreach ($palabras as $palabra) {
                foreach (['p.nombre', 'p.codigo', 'p.marca', 'p.equivalentes', 'p.descripcion', 'f.nombre', 'p.detalles'] as $columna) {
                    $q->orLike($columna, $palabra);
                }
            }
            $q->groupEnd();
        }

        return $q->orderBy('p.destacado', 'DESC')->orderBy('p.nombre', 'ASC')->limit($limite)->get()->getResultArray();
    }

    /** @return array<string, mixed>|null */
    public function producto(int $idEmpresa, int $id): ?array
    {
        return db_connect()->table('producto')
            ->where('id_empresa', $idEmpresa)->where('id', $id)->where('activo', 1)->where('deleted_at', null)
            ->get(1)->getRowArray();
    }

    // ───────────── cliente ─────────────

    /** @return array{nombre: ?string, telefono: ?string} */
    public function cliente(int $idConversacion): array
    {
        $fila = db_connect()->table('conversacion cv')
            ->select('c.telefono, p.nombre, p.nombre_completo')
            ->join('cliente c', 'c.id = cv.id_cliente', 'left')
            ->join('cliente_perfil p', 'p.id_cliente = cv.id_cliente AND p.deleted_at IS NULL', 'left')
            ->where('cv.id', $idConversacion)->get(1)->getRowArray();
        $nombre = trim((string) ($fila['nombre'] ?? '')) ?: trim((string) ($fila['nombre_completo'] ?? ''));

        return ['nombre' => $nombre !== '' ? $nombre : null, 'telefono' => trim((string) ($fila['telefono'] ?? '')) ?: null];
    }

    /** @return array<string, string> */
    private function datos(mixed $json): array
    {
        $datos = json_decode((string) ($json ?? ''), true);
        if (! is_array($datos)) {
            return [];
        }

        return array_map('strval', array_filter($datos, 'is_scalar'));
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function pendienteArray(array $f): array
    {
        return [
            'id' => (int) $f['id'],
            'id_conversacion' => $f['id_conversacion'] !== null ? (int) $f['id_conversacion'] : null,
            'fecha' => $f['created_at'],
            'telefono' => $f['telefono'],
            'cliente' => $f['cliente'],
            'campo' => (string) $f['campo'],
            'valor' => (string) $f['valor'],
            'datos' => $this->datos($f['datos']),
            'busca' => $f['busca'],
            'estado' => (string) $f['estado'],
        ];
    }
}
