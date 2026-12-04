<?php

namespace Belly\Services;

use Belly\Configuracion\UseCases\SuscripcionUseCase;

/**
 * Lo que la sesión necesita saber de la suscripción: prueba, activa, por pagar, suspendida o cancelada.
 * Suspendida o cancelada = bloqueada: el admin solo entra a Membresía y los asesores no entran.
 * Los chats que llegan por WhatsApp siguen guardándose.
 */
class EstadoCuenta
{
    public const DIAS_PRUEBA = 6;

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

    /** @return array<string, mixed> */
    public static function sinCobro(): array
    {
        return [
            'estado' => 'activa',
            'prueba_hasta' => null,
            'dias_restantes' => 0,
            'periodo_inicio' => null,
            'periodo_fin' => null,
            'gracia_hasta' => null,
            'renovar' => true,
            'suspendida_at' => null,
            'cancelada_at' => null,
            'motivo' => null,
            'pago' => null,
            'proximo_cobro' => null,
        ];
    }

    public function bloqueada(int $idEmpresa): bool
    {
        return in_array($this->estado($idEmpresa), SuscripcionUseCase::BLOQUEADAS, true);
    }

    /** Estado corto, guardado un minuto: lo consulta el filtro en cada petición. */
    public function estado(int $idEmpresa): ?string
    {
        if ($idEmpresa <= 0 || ! SuscripcionUseCase::disponible()) {
            return null;
        }

        $estado = cache()->remember(
            'estado_cuenta_' . $idEmpresa,
            60,
            fn (): string => (string) ((new SuscripcionUseCase())->sincronizar($idEmpresa)['estado'] ?? 'activa'),
        );

        return is_string($estado) ? $estado : null;
    }

    /** @return array<string, mixed> */
    public function deEmpresa(int $idEmpresa): array
    {
        if ($idEmpresa <= 0 || ! SuscripcionUseCase::disponible() || Autorizacion::esEmpresaDueño($idEmpresa)) {
            return self::sinCobro();
        }

        return (new SuscripcionUseCase())->estadoPublico($idEmpresa);
    }
}
