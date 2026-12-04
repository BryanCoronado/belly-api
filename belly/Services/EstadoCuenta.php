<?php

namespace Belly\Services;

use Belly\Configuracion\UseCases\PagoUseCase;

/**
 * Prueba, al día, por pagar o vencida. Una cuenta vencida solo puede entrar a Membresía;
 * los chats que llegan por WhatsApp siguen entrando.
 */
class EstadoCuenta
{
    public const DIAS_PRUEBA = 6;

    /** Días que tiene una empresa para pagar el mes antes de quedar vencida. */
    public const DIAS_PARA_PAGAR = 3;

    public static function finPrueba(?string $clavePlan = null): string
    {
        $dias = self::diasConfigurados($clavePlan);
        if ($dias <= 0) {
            return date('Y-m-d H:i:s');
        }

        return date('Y-m-d H:i:s', strtotime('+' . $dias . ' days'));
    }

    /** Los días los pone el dueño en el plan elegido al registrarse. Si no hay columna, siguen siendo 6. */
    public static function diasConfigurados(?string $clavePlan = null): int
    {
        if (! db_connect()->fieldExists('dias_prueba', 'plan')) {
            return self::DIAS_PRUEBA;
        }

        $consulta = db_connect()->table('plan')
            ->select('dias_prueba')
            ->where('deleted_at', null);
        $clave = trim((string) $clavePlan);
        $consulta->where('clave', $clave !== '' ? $clave : 'base');
        $fila = $consulta->get()->getRowArray();

        return $fila === null ? self::DIAS_PRUEBA : max(0, (int) $fila['dias_prueba']);
    }

    public static function olvidar(int $idEmpresa): void
    {
        cache()->delete('estado_cuenta_' . $idEmpresa);
    }

    /** Fecha hasta la que dura la prueba, si aún no termina. */
    public static function pruebaVigente(int $idEmpresa): ?string
    {
        $hasta = self::pruebaHasta($idEmpresa);

        return $hasta !== null && strtotime($hasta) > time() ? $hasta : null;
    }

    /** La prueba se cierra en cuanto la empresa paga. */
    public static function cerrarPrueba(int $idEmpresa): void
    {
        if (self::pruebaVigente($idEmpresa) !== null) {
            db_connect()->table('empresa')->where('id', $idEmpresa)->update(['prueba_hasta' => date('Y-m-d H:i:s')]);
        }
        self::olvidar($idEmpresa);
    }

    public function bloqueada(int $idEmpresa): bool
    {
        if ($idEmpresa <= 0) {
            return false;
        }

        return (bool) cache()->remember(
            'estado_cuenta_' . $idEmpresa,
            60,
            fn (): int => $this->deEmpresa($idEmpresa)['estado'] === 'vencida' ? 1 : 0,
        );
    }

    /**
     * @return array{estado: string, prueba_hasta: ?string, dias_restantes: int, pago: ?array<string, mixed>}
     */
    public function deEmpresa(int $idEmpresa): array
    {
        $hasta = self::pruebaHasta($idEmpresa);
        $salida = ['estado' => 'activa', 'prueba_hasta' => $hasta, 'dias_restantes' => 0, 'pago' => null];
        if ($idEmpresa <= 0 || Autorizacion::esEmpresaDueño($idEmpresa)) {
            return $salida;
        }

        if ($hasta !== null && strtotime($hasta) > time()) {
            $salida['estado'] = 'prueba';
            $salida['dias_restantes'] = max(1, (int) ceil((strtotime($hasta) - time()) / 86400));

            return $salida;
        }

        if (! db_connect()->tableExists('pago')) {
            return $salida;
        }
        (new PagoUseCase())->sincronizarCargoMes($idEmpresa);

        $pendiente = db_connect()->table('pago')
            ->where('id_empresa', $idEmpresa)
            ->whereIn('estado', ['pendiente', 'vencido'])
            ->orderBy('vencimiento', 'ASC')
            ->get()
            ->getRowArray();
        if ($pendiente === null) {
            return $salida;
        }

        $vence = (string) ($pendiente['vencimiento'] ?? '');
        $vencida = $pendiente['estado'] === 'vencido' || ($vence !== '' && strtotime($vence . ' 23:59:59') < time());
        $pago = (new CambioMoneda())->aplicarPago([
            'monto' => (float) $pendiente['monto'],
            'moneda' => (string) $pendiente['moneda'],
            'periodo' => (string) $pendiente['periodo'],
            'vencimiento' => $vence ?: null,
        ], $idEmpresa);

        $salida['estado'] = $vencida ? 'vencida' : 'por_pagar';
        $salida['pago'] = $pago;

        return $salida;
    }

    private static function pruebaHasta(int $idEmpresa): ?string
    {
        if ($idEmpresa <= 0 || ! db_connect()->fieldExists('prueba_hasta', 'empresa')) {
            return null;
        }
        $fila = db_connect()->table('empresa')->select('prueba_hasta')->where('id', $idEmpresa)->get()->getRowArray();
        $hasta = (string) ($fila['prueba_hasta'] ?? '');

        return $hasta !== '' ? $hasta : null;
    }
}
