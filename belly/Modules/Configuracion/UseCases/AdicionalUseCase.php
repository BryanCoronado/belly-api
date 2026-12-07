<?php

namespace Belly\Configuracion\UseCases;

use Belly\Services\Autorizacion;
use Belly\Services\CambioMoneda;

/** Lo que una empresa suma a su plan y cuánto le sube al mes. */
class AdicionalUseCase
{
    /** Campos del plan que un adicional puede subir. */
    public const CAMPOS = [
        'max_numeros',
        'max_personas',
        'max_conversaciones',
        'max_flujos',
        'max_equipos',
        'max_envios',
        'max_personas_equipo',
        'max_plantillas',
        'max_respuestas',
        'max_productos',
        'max_familias',
        'incluye_agente_ia',
    ];

    /** Topes que solo sirven si el plan trae su módulo: sumar campañas sin envíos masivos no tiene sentido. */
    public const MODULO_DE_CAMPO = [
        'max_envios' => 'envios',
        'max_productos' => 'catalogo',
        'max_familias' => 'catalogo',
        'max_equipos' => 'reparto',
        'max_personas_equipo' => 'reparto',
    ];

    /** @return array<int, array<string, mixed>> */
    public function listar(?string $codigoPais = null): array
    {
        Autorizacion::exigirOperadorPlataforma('No autorizado para administrar adicionales.');
        if (! $this->hayTablas()) {
            return [];
        }

        $cambio = new CambioMoneda();
        $codigo = trim((string) $codigoPais);

        return array_map(function (array $fila) use ($cambio, $codigo): array {
            $item = $this->presentar($fila);

            return $codigo === '' ? $item : $cambio->aplicarCodigoPais($item, $codigo);
        }, $this->catalogo(false));
    }

    /** @param array<string, mixed> $datos */
    public function guardar(array $datos, ?int $id = null): array
    {
        Autorizacion::exigirOperadorPlataforma('No autorizado para administrar adicionales.');
        $this->exigirTablas();
        $db = db_connect();

        $nombre = trim((string) ($datos['nombre'] ?? ''));
        if ($nombre === '') {
            throw new \Exception('El adicional necesita un nombre.');
        }
        $campo = (string) ($datos['campo'] ?? '');
        if (! in_array($campo, self::CAMPOS, true)) {
            throw new \Exception('Elige qué sube este adicional.');
        }
        $clave = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) ($datos['clave'] ?? $nombre))), '-');
        if ($clave === '') {
            throw new \Exception('El adicional necesita un nombre corto.');
        }
        $ocupada = $db->table('adicional')->where('clave', $clave)->where('deleted_at', null);
        if ($id) {
            $ocupada->where('id !=', $id);
        }
        if ($ocupada->countAllResults() > 0) {
            throw new \Exception('Ya hay un adicional con ese nombre.');
        }

        $fila = [
            'clave' => $clave,
            'nombre' => $nombre,
            'descripcion' => trim((string) ($datos['descripcion'] ?? '')) ?: null,
            'campo' => $campo,
            'cantidad' => $campo === 'incluye_agente_ia' ? 1 : max(1, (int) ($datos['cantidad'] ?? 1)),
            'precio_mensual' => max(0, (float) ($datos['precio_mensual'] ?? 0)),
            'moneda' => strtoupper(substr(trim((string) ($datos['moneda'] ?? 'PEN')), 0, 3)) ?: 'PEN',
            'maximo' => $campo === 'incluye_agente_ia' ? 1 : max(0, (int) ($datos['maximo'] ?? 0)),
            'activo' => filter_var($datos['activo'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'orden' => (int) ($datos['orden'] ?? 0),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($id) {
            if ($this->buscar($id) === null) {
                throw new \Exception('No encontramos ese adicional.');
            }
            $db->table('adicional')->where('id', $id)->update($fila);
        } else {
            $fila['created_at'] = $fila['updated_at'];
            $db->table('adicional')->insert($fila);
            $id = (int) $db->insertID();
        }

        return $this->presentar($this->buscar($id) ?? []);
    }

    public function eliminar(int $id): void
    {
        Autorizacion::exigirOperadorPlataforma('No autorizado para administrar adicionales.');
        $this->exigirTablas();
        $usos = db_connect()->table('empresa_adicional')->where('id_adicional', $id)->where('cantidad >', 0)->countAllResults();
        if ($usos > 0) {
            throw new \Exception('Hay empresas que lo tienen. Ocúltalo en vez de borrarlo.');
        }
        db_connect()->table('adicional')->where('id', $id)->update(['deleted_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * Catálogo para Membresía, con lo que ya tiene la empresa y el precio en su moneda.
     *
     * @param array<string, mixed> $planBase Plan sin adicionales.
     * @return array<int, array<string, mixed>>
     */
    public function deEmpresa(int $idEmpresa, array $planBase, CambioMoneda $cambio): array
    {
        if (! $this->hayTablas()) {
            return [];
        }

        $contratados = $this->contratados($idEmpresa);
        $salida = [];
        foreach ($this->catalogo(true) as $fila) {
            $item = $cambio->aplicarPlan($this->presentar($fila), $idEmpresa);
            $item['contratado'] = $contratados[(int) $fila['id']] ?? 0;
            $item['aplica'] = $this->aplica((string) $fila['campo'], $planBase);
            $salida[] = $item;
        }

        return $salida;
    }

    /** @param array<string, mixed> $datos */
    public function contratar(int $idAdicional, array $datos): array
    {
        Autorizacion::exigirAdministradorEmpresa('Solo el administrador puede cambiar el plan.');
        $this->exigirTablas();
        $idEmpresa = (int) (id_empresa_sesion() ?? 0);
        if ($idEmpresa <= 0) {
            throw new \DomainException('No hay empresa en la sesión.');
        }

        $fila = $this->buscar($idAdicional);
        if ($fila === null || (int) $fila['activo'] !== 1) {
            throw new \DomainException('Ese adicional ya no está disponible.');
        }

        $cantidad = max(0, (int) ($datos['cantidad'] ?? 0));
        $maximo = (int) $fila['maximo'];
        if ($maximo > 0 && $cantidad > $maximo) {
            throw new \DomainException('Puedes sumar hasta ' . $maximo . ' de este adicional.');
        }
        $base = cupo()->planBase($idEmpresa);
        if ($cantidad > 0 && ! empty($base['colaborador'])) {
            throw new \DomainException('Tu plan Colaborador ya incluye todo, sin límites.');
        }
        if ($cantidad > 0 && ! $this->aplica((string) $fila['campo'], $base)) {
            $modulo = self::MODULO_DE_CAMPO[(string) $fila['campo']] ?? null;
            throw new \DomainException($modulo !== null && empty($base['modulos'][$modulo]) ? \Belly\Services\ModulosPlan::mensaje($modulo) : 'Tu plan ya incluye esto sin tope.');
        }

        $db = db_connect();
        $ahora = date('Y-m-d H:i:s');
        $existe = $db->table('empresa_adicional')->where('id_empresa', $idEmpresa)->where('id_adicional', $idAdicional)->get()->getRowArray();
        if ($cantidad === 0) {
            $db->table('empresa_adicional')->where('id_empresa', $idEmpresa)->where('id_adicional', $idAdicional)->delete();
        } elseif ($existe !== null) {
            $db->table('empresa_adicional')->where('id', $existe['id'])->update(['cantidad' => $cantidad, 'updated_at' => $ahora]);
        } else {
            $db->table('empresa_adicional')->insert([
                'id_empresa' => $idEmpresa,
                'id_adicional' => $idAdicional,
                'cantidad' => $cantidad,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        (new PagoUseCase())->sincronizarCargoMes($idEmpresa);

        return (new PagoUseCase())->listarEmpresa();
    }

    /**
     * Unidades extra por campo del plan (ej. max_numeros => 2).
     *
     * @return array<string, int>
     */
    public function extras(int $idEmpresa): array
    {
        if ($idEmpresa <= 0 || ! $this->hayTablas()) {
            return [];
        }

        $filas = db_connect()->table('empresa_adicional ea')
            ->select('a.campo, a.cantidad AS unidad, ea.cantidad')
            ->join('adicional a', 'a.id = ea.id_adicional')
            ->where('ea.id_empresa', $idEmpresa)
            ->where('ea.cantidad >', 0)
            ->where('a.deleted_at', null)
            ->get()
            ->getResultArray();

        $suma = [];
        foreach ($filas as $fila) {
            $campo = (string) $fila['campo'];
            $suma[$campo] = ($suma[$campo] ?? 0) + (int) $fila['unidad'] * (int) $fila['cantidad'];
        }

        return $suma;
    }

    /** Lo que suman los adicionales al mes, en la moneda indicada. */
    public function montoMensual(int $idEmpresa, string $moneda, ?CambioMoneda $cambio = null): float
    {
        if ($idEmpresa <= 0 || ! $this->hayTablas()) {
            return 0.0;
        }

        $cambio ??= new CambioMoneda();
        $filas = db_connect()->table('empresa_adicional ea')
            ->select('a.precio_mensual, a.moneda, ea.cantidad')
            ->join('adicional a', 'a.id = ea.id_adicional')
            ->where('ea.id_empresa', $idEmpresa)
            ->where('ea.cantidad >', 0)
            ->where('a.deleted_at', null)
            ->get()
            ->getResultArray();

        $total = 0.0;
        foreach ($filas as $fila) {
            $monto = (float) $fila['precio_mensual'] * (int) $fila['cantidad'];
            $total += $cambio->convertir($monto, (string) $fila['moneda'], $moneda) ?? $monto;
        }

        return round($total, 2);
    }

    /** @param array<string, mixed> $planBase */
    private function aplica(string $campo, array $planBase): bool
    {
        if (! empty($planBase['colaborador'])) {
            return false;
        }
        if ($campo === 'incluye_agente_ia') {
            return empty($planBase['incluye_agente_ia']);
        }
        $modulo = self::MODULO_DE_CAMPO[$campo] ?? null;
        if ($modulo !== null && empty($planBase['modulos'][$modulo])) {
            return false;
        }

        return (int) ($planBase[$campo] ?? 0) > 0;
    }

    /** @return array<int, int> */
    private function contratados(int $idEmpresa): array
    {
        $mapa = [];
        $filas = db_connect()->table('empresa_adicional')->where('id_empresa', $idEmpresa)->get()->getResultArray();
        foreach ($filas as $fila) {
            $mapa[(int) $fila['id_adicional']] = (int) $fila['cantidad'];
        }

        return $mapa;
    }

    /** @return array<int, array<string, mixed>> */
    private function catalogo(bool $soloActivos): array
    {
        $q = db_connect()->table('adicional')->where('deleted_at', null)->orderBy('orden', 'ASC')->orderBy('id', 'ASC');
        if ($soloActivos) {
            $q->where('activo', 1);
        }

        return $q->get()->getResultArray();
    }

    /** @return array<string, mixed>|null */
    private function buscar(int $id): ?array
    {
        return db_connect()->table('adicional')->where('id', $id)->where('deleted_at', null)->get()->getRowArray();
    }

    /** @param array<string, mixed> $fila */
    private function presentar(array $fila): array
    {
        return [
            'id' => (int) ($fila['id'] ?? 0),
            'clave' => (string) ($fila['clave'] ?? ''),
            'nombre' => (string) ($fila['nombre'] ?? ''),
            'descripcion' => (string) ($fila['descripcion'] ?? ''),
            'campo' => (string) ($fila['campo'] ?? ''),
            'cantidad' => (int) ($fila['cantidad'] ?? 1),
            'precio_mensual' => (float) ($fila['precio_mensual'] ?? 0),
            'moneda' => (string) ($fila['moneda'] ?? 'PEN'),
            'maximo' => (int) ($fila['maximo'] ?? 0),
            'activo' => (int) ($fila['activo'] ?? 0) === 1,
            'orden' => (int) ($fila['orden'] ?? 0),
        ];
    }

    private function hayTablas(): bool
    {
        $db = db_connect();

        return $db->tableExists('adicional') && $db->tableExists('empresa_adicional');
    }

    private function exigirTablas(): void
    {
        if (! $this->hayTablas()) {
            throw new \Exception('Falta actualizar la base para los adicionales.');
        }
    }
}
