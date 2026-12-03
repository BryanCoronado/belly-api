<?php

namespace Belly\Configuracion\UseCases;

use Belly\Services\Autorizacion;
use Belly\Services\EstadoCuenta;

class PagoUseCase
{
    /** @return array<int, array<string, mixed>> */
    public function listarOperador(): array
    {
        Autorizacion::exigirOperadorPlataforma();

        return $this->filas(null);
    }

    /** @return array{plan: array<string, mixed>, uso: array<string, int>, pagos: array<int, array<string, mixed>>} */
    public function listarEmpresa(): array
    {
        Autorizacion::exigirAdministradorEmpresa();
        helper('vip2system');
        $id = (int) (id_empresa_sesion() ?? 0);

        $resumen = cupo()->resumen($id);
        $base = cupo()->planBase($id);
        $cambio = new \Belly\Services\CambioMoneda();
        $adicionales = new AdicionalUseCase();
        $moneda = (string) ($base['moneda'] ?? 'PEN');
        $total = (float) ($base['precio_mensual'] ?? 0) + $adicionales->montoMensual($id, $moneda, $cambio);
        $monedaLocal = $cambio->monedaDeEmpresa($id);
        $totalLocal = $cambio->convertir($total, $moneda, $monedaLocal);

        return [
            'plan' => $cambio->aplicarPlan($resumen['plan'], $id),
            'uso' => $resumen['uso'],
            'planes' => array_map(
                static fn (array $fila): array => $cambio->aplicarPlan($fila, $id),
                (new PlanUseCase())->catalogoActivo(),
            ),
            'adicionales' => $adicionales->deEmpresa($id, $base, $cambio),
            'total' => [
                'monto' => round($total, 2),
                'moneda' => $moneda,
                'monto_local' => $totalLocal,
                'moneda_local' => $totalLocal === null ? null : $monedaLocal,
            ],
            'pagos' => array_map(static fn (array $fila): array => $cambio->aplicarPago($fila, $id), $this->filas($id)),
            'estado_cuenta' => (new EstadoCuenta())->deEmpresa($id),
        ];
    }

    /** @param array<string, mixed> $datos */
    public function registrar(array $datos): array
    {
        Autorizacion::exigirOperadorPlataforma();
        $idEmpresa = (int) ($datos['id_empresa'] ?? 0);
        if ($idEmpresa <= 0) {
            throw new \Exception('Falta la empresa.');
        }

        return $this->guardarCargo($idEmpresa, $datos);
    }

    /** @param array<string, mixed> $datos */
    public function marcar(int $id, array $datos): array
    {
        Autorizacion::exigirOperadorPlataforma();
        $fila = db_connect()->table('pago')->where('id', $id)->get()->getRowArray();
        if ($fila === null) {
            throw new \Exception('No encontramos ese pago.');
        }

        $estado = trim((string) ($datos['estado'] ?? 'pagado'));
        if (! in_array($estado, ['pendiente', 'pagado', 'vencido', 'anulado'], true)) {
            throw new \Exception('Estado no válido.');
        }

        $cambios = [
            'estado' => $estado,
            'metodo' => trim((string) ($datos['metodo'] ?? $fila['metodo'] ?? '')) ?: null,
            'referencia' => trim((string) ($datos['referencia'] ?? $fila['referencia'] ?? '')) ?: null,
            'nota' => trim((string) ($datos['nota'] ?? $fila['nota'] ?? '')) ?: null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $cambios['pagado_at'] = $estado === 'pagado' ? date('Y-m-d H:i:s') : null;
        db_connect()->table('pago')->where('id', $id)->update($cambios);
        if ($estado === 'pagado') {
            EstadoCuenta::cerrarPrueba((int) $fila['id_empresa']);
        }
        EstadoCuenta::olvidar((int) $fila['id_empresa']);

        return $this->presentar(array_merge($fila, $cambios), $this->nombres());
    }

    /** @param array<string, mixed> $plan */
    public function asegurarCargoMes(int $idEmpresa, array $plan): void
    {
        $this->sincronizarCargoMes($idEmpresa, $plan);
    }

    /**
     * Cargo del mes = plan + adicionales. Si ya hay uno pendiente, se corrige el monto;
     * uno ya pagado no se toca.
     *
     * @param array<string, mixed>|null $plan
     */
    public function sincronizarCargoMes(int $idEmpresa, ?array $plan = null): void
    {
        if ($idEmpresa <= 0 || ! db_connect()->tableExists('pago')) {
            return;
        }

        if (EstadoCuenta::pruebaVigente($idEmpresa) !== null) {
            return;
        }
        EstadoCuenta::olvidar($idEmpresa);

        $plan ??= cupo()->planBase($idEmpresa);
        $moneda = (string) ($plan['moneda'] ?? 'PEN');
        $monto = round((float) ($plan['precio_mensual'] ?? 0) + (new AdicionalUseCase())->montoMensual($idEmpresa, $moneda), 2);

        $periodo = date('Y-m');
        $filas = db_connect()->table('pago')
            ->where('id_empresa', $idEmpresa)
            ->where('periodo', $periodo)
            ->whereIn('estado', ['pendiente', 'pagado'])
            ->get()
            ->getResultArray();
        foreach ($filas as $fila) {
            if ($fila['estado'] === 'pagado') {
                return;
            }
        }

        $pendiente = $filas[0] ?? null;
        if ($pendiente !== null) {
            db_connect()->table('pago')->where('id', $pendiente['id'])->update($monto > 0 ? [
                'id_plan' => (int) ($plan['id'] ?? 0) ?: null,
                'monto' => $monto,
                'moneda' => $moneda,
                'updated_at' => date('Y-m-d H:i:s'),
            ] : [
                'estado' => 'anulado',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return;
        }
        if ($monto <= 0) {
            return;
        }

        $this->insertar($idEmpresa, [
            'id_plan' => (int) ($plan['id'] ?? 0),
            'periodo' => $periodo,
            'monto' => $monto,
            'moneda' => $moneda,
            'estado' => 'pendiente',
            'vencimiento' => $this->vencimientoCargo($idEmpresa),
        ]);
    }

    /** Recién terminada la prueba se paga ese mismo día; los meses siguientes hay unos días de margen. */
    private function vencimientoCargo(int $idEmpresa): string
    {
        $fila = db_connect()->fieldExists('prueba_hasta', 'empresa')
            ? db_connect()->table('empresa')->select('prueba_hasta')->where('id', $idEmpresa)->get()->getRowArray()
            : null;
        $finPrueba = (string) ($fila['prueba_hasta'] ?? '');
        if ($finPrueba !== '' && date('Y-m', strtotime($finPrueba)) === date('Y-m')) {
            return date('Y-m-d', strtotime($finPrueba));
        }

        return date('Y-m-d', strtotime('+' . EstadoCuenta::DIAS_PARA_PAGAR . ' days'));
    }

    /**
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    private function guardarCargo(int $idEmpresa, array $datos): array
    {
        $periodo = preg_match('/^\d{4}-\d{2}$/', (string) ($datos['periodo'] ?? ''))
            ? (string) $datos['periodo']
            : date('Y-m');
        $monto = max(0, (float) ($datos['monto'] ?? 0));
        if ($monto <= 0) {
            throw new \Exception('El monto tiene que ser mayor a 0.');
        }

        $id = $this->insertar($idEmpresa, [
            'id_plan' => (int) ($datos['id_plan'] ?? 0) ?: null,
            'periodo' => $periodo,
            'monto' => $monto,
            'moneda' => strtoupper(substr((string) ($datos['moneda'] ?? 'PEN'), 0, 3)),
            'estado' => in_array($datos['estado'] ?? '', ['pendiente', 'pagado'], true) ? $datos['estado'] : 'pendiente',
            'metodo' => trim((string) ($datos['metodo'] ?? '')) ?: null,
            'referencia' => trim((string) ($datos['referencia'] ?? '')) ?: null,
            'nota' => trim((string) ($datos['nota'] ?? '')) ?: null,
            'vencimiento' => $datos['vencimiento'] ?? date('Y-m-t'),
            'pagado_at' => ($datos['estado'] ?? '') === 'pagado' ? date('Y-m-d H:i:s') : null,
        ]);

        $fila = db_connect()->table('pago')->where('id', $id)->get()->getRowArray() ?? [];
        if (($fila['estado'] ?? '') === 'pagado') {
            EstadoCuenta::cerrarPrueba($idEmpresa);
        }
        EstadoCuenta::olvidar($idEmpresa);

        return $this->presentar($fila, $this->nombres());
    }

    /** @param array<string, mixed> $datos */
    private function insertar(int $idEmpresa, array $datos): int
    {
        db_connect()->table('pago')->insert([
            'id_empresa' => $idEmpresa,
            'id_plan' => $datos['id_plan'] ?: null,
            'periodo' => $datos['periodo'],
            'monto' => $datos['monto'],
            'moneda' => $datos['moneda'] ?? 'PEN',
            'estado' => $datos['estado'] ?? 'pendiente',
            'metodo' => $datos['metodo'] ?? null,
            'referencia' => $datos['referencia'] ?? null,
            'nota' => $datos['nota'] ?? null,
            'vencimiento' => $datos['vencimiento'] ?? null,
            'pagado_at' => $datos['pagado_at'] ?? null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) db_connect()->insertID();
    }

    /** @return array<int, array<string, mixed>> */
    private function filas(?int $idEmpresa): array
    {
        if (! db_connect()->tableExists('pago')) {
            return [];
        }

        $q = db_connect()->table('pago')->orderBy('periodo', 'DESC')->orderBy('id', 'DESC');
        if ($idEmpresa) {
            $q->where('id_empresa', $idEmpresa);
        }
        $nombres = $this->nombres();
        $salida = [];
        foreach ($q->get()->getResultArray() as $fila) {
            $salida[] = $this->presentar($fila, $nombres);
        }

        return $salida;
    }

    /**
     * @param array<string, mixed> $fila
     * @param array<int, string> $nombres
     * @return array<string, mixed>
     */
    private function presentar(array $fila, array $nombres): array
    {
        $idEmpresa = (int) ($fila['id_empresa'] ?? 0);

        return [
            'id' => (int) ($fila['id'] ?? 0),
            'id_empresa' => $idEmpresa,
            'empresa' => $nombres[$idEmpresa] ?? '',
            'id_plan' => (int) ($fila['id_plan'] ?? 0) ?: null,
            'periodo' => (string) ($fila['periodo'] ?? ''),
            'monto' => (float) ($fila['monto'] ?? 0),
            'moneda' => (string) ($fila['moneda'] ?? 'PEN'),
            'estado' => (string) ($fila['estado'] ?? 'pendiente'),
            'metodo' => $fila['metodo'] ?? null,
            'referencia' => $fila['referencia'] ?? null,
            'nota' => $fila['nota'] ?? null,
            'vencimiento' => $fila['vencimiento'] ?? null,
            'pagado_at' => $fila['pagado_at'] ?? null,
            'creado' => $fila['created_at'] ?? null,
        ];
    }

    /** @return array<int, string> */
    private function nombres(): array
    {
        $mapa = [];
        foreach (db_connect()->table('empresa')->select('id, nombre')->get()->getResultArray() as $fila) {
            $mapa[(int) $fila['id']] = (string) $fila['nombre'];
        }

        return $mapa;
    }
}
