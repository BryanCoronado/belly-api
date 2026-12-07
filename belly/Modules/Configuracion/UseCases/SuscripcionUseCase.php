<?php

namespace Belly\Configuracion\UseCases;

use Belly\Services\Autorizacion;
use Belly\Services\CambioMoneda;
use Belly\Services\EstadoCuenta;

/**
 * Ciclo de vida de la suscripción de cada empresa:
 *
 *   prueba ──(termina la prueba)──▶ por_pagar ──(paga)──▶ activa ──(termina el periodo)──▶ por_pagar …
 *                                      │                     │
 *                                      └─(pasa la gracia)─▶ suspendida      └─(no renovar)─▶ cancelada
 *
 * Todo se decide por fechas guardadas: sincronizar() se puede llamar las veces que sea y da lo mismo.
 * aplicarPago() es la única puerta para activar o renovar: la usan el dueño a mano y, después, la pasarela.
 */
class SuscripcionUseCase
{
    public const PRUEBA = 'prueba';
    public const ACTIVA = 'activa';
    public const POR_PAGAR = 'por_pagar';
    public const SUSPENDIDA = 'suspendida';
    public const CANCELADA = 'cancelada';

    public const BLOQUEADAS = [self::SUSPENDIDA, self::CANCELADA];

    private const CACHE_BLOQUEADAS = 'suscripciones_bloqueadas';

    private static ?bool $disponible = null;

    public static function disponible(): bool
    {
        return self::$disponible ??= db_connect()->tableExists('suscripcion');
    }

    /** Mismo día del mes siguiente; si ese día no existe (31 → febrero), el último del mes. */
    public static function sumarMeses(string $desde, int $meses = 1): string
    {
        $fecha = new \DateTimeImmutable($desde);
        $dia = (int) $fecha->format('j');
        $base = $fecha->modify('first day of this month')->modify('+' . $meses . ' month');
        $dia = min($dia, (int) $base->format('t'));

        return $base->setDate((int) $base->format('Y'), (int) $base->format('n'), $dia)->format('Y-m-d H:i:s');
    }

    /** Empresas que no pueden usar el CRM ni sus automatizaciones. */
    public static function idsBloqueadas(): array
    {
        if (! self::disponible()) {
            return [];
        }

        return cache()->remember(self::CACHE_BLOQUEADAS, 60, static fn (): array => array_map(
            'intval',
            array_column(
                db_connect()->table('suscripcion')->select('id_empresa')->whereIn('estado', self::BLOQUEADAS)->get()->getResultArray(),
                'id_empresa'
            )
        ));
    }

    // ───────────────────────── alta ─────────────────────────

    /** Al crear la empresa: empieza la prueba del plan elegido (o el cobro, si el plan no trae prueba). */
    public function iniciar(int $idEmpresa, ?int $idPlan, ?string $finPrueba): void
    {
        if (! self::disponible() || $idEmpresa <= 0 || $this->leer($idEmpresa) !== null) {
            return;
        }

        $ahora = date('Y-m-d H:i:s');
        $fin = $finPrueba !== null && $finPrueba !== '' ? $finPrueba : $ahora;
        $this->insertar([
            'id_empresa' => $idEmpresa,
            'id_plan' => $idPlan ?: null,
            'estado' => self::PRUEBA,
            'prueba_inicio' => $ahora,
            'prueba_fin' => $fin,
        ], 'alta', strtotime($fin) > time()
            ? 'Empieza la prueba gratis hasta el ' . $this->fechaTexto($fin) . '.'
            : 'Alta sin días de prueba.');

        $this->sincronizar($idEmpresa);
    }

    /** Empresas creadas antes de las suscripciones: se arma la fila con lo que ya se sabe de ellas. */
    private function crearDesdeEmpresa(int $idEmpresa): ?array
    {
        $db = db_connect();
        $columnas = $db->fieldExists('prueba_hasta', 'empresa') ? 'id, id_plan, prueba_hasta, created_at' : 'id, id_plan, created_at';
        $empresa = $db->table('empresa')->select($columnas)->where('id', $idEmpresa)->where('deleted_at', null)->get()->getRowArray();
        if ($empresa === null) {
            return null;
        }

        $ahora = date('Y-m-d H:i:s');
        $fila = ['id_empresa' => $idEmpresa, 'id_plan' => (int) ($empresa['id_plan'] ?? 0) ?: null];
        $pruebaHasta = (string) ($empresa['prueba_hasta'] ?? '');

        if (Autorizacion::esEmpresaDueño($idEmpresa)) {
            $detalle = 'Cuenta del dueño: no se cobra.';
            $fila['estado'] = self::ACTIVA;
        } elseif ($pruebaHasta !== '' && strtotime($pruebaHasta) > time()) {
            $detalle = 'Sigue en prueba hasta el ' . $this->fechaTexto($pruebaHasta) . '.';
            $fila += ['estado' => self::PRUEBA, 'prueba_inicio' => $empresa['created_at'] ?? $ahora, 'prueba_fin' => $pruebaHasta];
        } elseif (($pagado = $this->pagadoDelMes($idEmpresa)) !== null) {
            $inicio = date('Y-m-01 00:00:00', strtotime($pagado['periodo'] . '-01'));
            $fin = self::sumarMeses($inicio);
            $db->table('pago')->where('id', $pagado['id'])->update(['periodo_inicio' => $inicio, 'periodo_fin' => $fin]);
            $detalle = 'Ya pagó el mes: activa hasta el ' . $this->fechaTexto($fin) . '.';
            $fila += ['estado' => self::ACTIVA, 'periodo_inicio' => $inicio, 'periodo_fin' => $fin];
        } elseif ($this->cobroMensual($idEmpresa)['monto'] <= 0) {
            $detalle = 'Plan sin costo.';
            $fila += ['estado' => self::ACTIVA, 'periodo_inicio' => $ahora, 'periodo_fin' => self::sumarMeses($ahora)];
        } else {
            $gracia = $this->masDias($ahora, $this->diasGracia());
            $detalle = 'Ya terminó su prueba: tiene hasta el ' . $this->fechaTexto($gracia) . ' para pagar.';
            $fila += [
                'estado' => self::POR_PAGAR,
                'prueba_inicio' => $empresa['created_at'] ?? $ahora,
                'prueba_fin' => $pruebaHasta !== '' ? $pruebaHasta : ($empresa['created_at'] ?? $ahora),
                'gracia_hasta' => $gracia,
            ];
        }

        $this->insertar($fila, 'migrada', $detalle);

        return $this->leer($idEmpresa);
    }

    // ───────────────────────── el reloj ─────────────────────────

    /** Avanza la suscripción según la fecha de hoy. Devuelve la fila al día. */
    public function sincronizar(int $idEmpresa): ?array
    {
        if (! self::disponible() || $idEmpresa <= 0 || Autorizacion::esEmpresaDueño($idEmpresa)) {
            return null;
        }

        $s = $this->leer($idEmpresa) ?? $this->crearDesdeEmpresa($idEmpresa);
        if ($s === null) {
            return null;
        }

        // Cada vuelta da como mucho un paso; el tope evita un bucle si las fechas vienen mal.
        for ($vuelta = 0; $vuelta < 6; $vuelta++) {
            if ($s['estado'] === self::PRUEBA && $this->llego($s['prueba_fin'])) {
                if ((int) $s['renovar'] !== 1) {
                    $s = $this->cambiar($s, [
                        'estado' => self::CANCELADA,
                        'cancelada_at' => $s['prueba_fin'],
                        'motivo' => 'No continuó tras la prueba',
                    ], 'cancelada', 'Terminó la prueba y había pedido no continuar.');
                    $this->avisarBloqueo($idEmpresa);
                    continue;
                }
                $s = $this->abrirCobro($s, (string) $s['prueba_fin'], 'alta');
                continue;
            }

            if ($s['estado'] === self::ACTIVA && $this->llego($s['periodo_fin'])) {
                if ((int) $s['renovar'] !== 1) {
                    $s = $this->cambiar($s, [
                        'estado' => self::CANCELADA,
                        'cancelada_at' => $s['periodo_fin'],
                        'motivo' => 'No se renovó',
                    ], 'cancelada', 'Terminó el periodo pagado y la renovación estaba apagada.');
                    $this->avisarBloqueo($idEmpresa);
                    continue;
                }
                $s = $this->abrirCobro($s, (string) $s['periodo_fin'], 'renovacion');
                continue;
            }

            if ($s['estado'] === self::POR_PAGAR) {
                if ($this->cobroAbierto($idEmpresa) === null) {
                    $s = $this->abrirCobro($s, $this->inicioSiguiente($s), empty($s['periodo_fin']) ? 'alta' : 'renovacion');
                    if ($s['estado'] !== self::POR_PAGAR) {
                        continue;
                    }
                }
                if ($this->llego($s['gracia_hasta'])) {
                    $s = $this->suspenderPorFaltaDePago($s);
                    continue;
                }
            }

            break;
        }

        return $s;
    }

    /** Lo llama el servidor de tiempo real cada pocos minutos. Devuelve cuántas cambiaron. */
    public function procesarTodas(int $limite = 200): int
    {
        if (! self::disponible()) {
            return 0;
        }

        $db = db_connect();
        $sinFila = $db->query(
            'SELECT e.id FROM empresa e LEFT JOIN suscripcion s ON s.id_empresa = e.id
             WHERE s.id IS NULL AND e.deleted_at IS NULL LIMIT ' . (int) $limite
        )->getResultArray();
        foreach ($sinFila as $fila) {
            try {
                $this->crearDesdeEmpresa((int) $fila['id']);
                $this->sincronizar((int) $fila['id']);
            } catch (\Throwable $e) {
                log_message('error', '[SUSCRIPCION] Alta de la empresa ' . $fila['id'] . ': ' . $e->getMessage());
            }
        }

        $ahora = date('Y-m-d H:i:s');
        $vencen = $db->table('suscripcion')->select('id_empresa')
            ->groupStart()
                ->groupStart()->where('estado', self::PRUEBA)->where('prueba_fin <=', $ahora)->groupEnd()
                ->orGroupStart()->where('estado', self::ACTIVA)->where('periodo_fin <=', $ahora)->groupEnd()
                ->orGroupStart()->where('estado', self::POR_PAGAR)->where('gracia_hasta <=', $ahora)->groupEnd()
            ->groupEnd()
            ->limit($limite)
            ->get()->getResultArray();

        $cambiadas = 0;
        foreach ($vencen as $fila) {
            $id = (int) $fila['id_empresa'];
            try {
                $antes = $this->leer($id)['estado'] ?? null;
                $despues = $this->sincronizar($id)['estado'] ?? null;
                $cambiadas += $antes !== $despues ? 1 : 0;
            } catch (\Throwable $e) {
                log_message('error', '[SUSCRIPCION] Empresa ' . $id . ': ' . $e->getMessage());
            }
        }

        return count($sinFila) + $cambiadas;
    }

    // ───────────────────────── pagos ─────────────────────────

    /**
     * Un cobro quedó pagado: activa o renueva la suscripción por un periodo.
     * La pasarela llamará esto mismo cuando confirme el pago.
     */
    public function aplicarPago(int $idPago): void
    {
        if (! self::disponible()) {
            return;
        }

        $db = db_connect();
        $pago = $db->table('pago')->where('id', $idPago)->get()->getRowArray();
        if ($pago === null || $pago['estado'] !== 'pagado') {
            return;
        }
        $idEmpresa = (int) $pago['id_empresa'];
        $s = $this->leer($idEmpresa) ?? $this->crearDesdeEmpresa($idEmpresa);
        if ($s === null || Autorizacion::esEmpresaDueño($idEmpresa)) {
            return;
        }

        $ahora = time();
        $inicio = (string) ($pago['periodo_inicio'] ?? '');
        if ($inicio === '') {
            $inicio = $s['estado'] === self::PRUEBA && $this->despuesDeHoy($s['prueba_fin'])
                ? (string) $s['prueba_fin']
                : ($s['estado'] === self::ACTIVA && $this->despuesDeHoy($s['periodo_fin']) ? (string) $s['periodo_fin'] : date('Y-m-d H:i:s', $ahora));
        }

        // Si ya tiene un periodo pagado por delante, este pago se suma al final (pago adelantado).
        $adelantado = $s['estado'] === self::ACTIVA && $this->despuesDeHoy($s['periodo_fin']);
        if ($adelantado && strtotime($inicio) < strtotime((string) $s['periodo_fin'])) {
            $inicio = (string) $s['periodo_fin'];
        }
        // Pagó tarde (suspendida, cancelada o el periodo ya pasó entero): el mes empieza hoy.
        if (in_array($s['estado'], self::BLOQUEADAS, true) || strtotime(self::sumarMeses($inicio)) <= $ahora) {
            $inicio = date('Y-m-d H:i:s', $ahora);
        }
        // Pagó durante la prueba: los días gratis se respetan y lo pagado empieza después.
        if ($s['estado'] === self::PRUEBA && $this->despuesDeHoy($s['prueba_fin']) && strtotime($inicio) < strtotime((string) $s['prueba_fin'])) {
            $inicio = (string) $s['prueba_fin'];
        }
        $fin = self::sumarMeses($inicio);

        $db->table('pago')->where('id', $idPago)->update([
            'periodo_inicio' => $inicio,
            'periodo_fin' => $fin,
            'periodo' => date('Y-m', strtotime($inicio)),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $estabaBloqueada = in_array($s['estado'], self::BLOQUEADAS, true);
        $this->cambiar($s, [
            'estado' => self::ACTIVA,
            'id_plan' => (int) ($pago['id_plan'] ?? 0) ?: $s['id_plan'],
            'periodo_inicio' => $adelantado && ! empty($s['periodo_inicio']) ? $s['periodo_inicio'] : $inicio,
            'periodo_fin' => $fin,
            'gracia_hasta' => null,
            'suspendida_at' => null,
            'cancelada_at' => null,
            'motivo' => null,
        ], $estabaBloqueada ? 'reactivada' : 'pagada', sprintf(
            'Pago de %s %s recibido. Cubre del %s al %s.',
            $pago['moneda'],
            number_format((float) $pago['monto'], 2),
            $this->fechaTexto($inicio),
            $this->fechaTexto($fin)
        ), $idPago);

        $this->avisar($idEmpresa, $estabaBloqueada ? 'reactivada' : 'pagada');
    }

    /** El dueño deshizo un pago: el periodo que compraba deja de estar cubierto. */
    public function revertirPago(int $idPago): void
    {
        if (! self::disponible()) {
            return;
        }

        $pago = db_connect()->table('pago')->where('id', $idPago)->get()->getRowArray();
        if ($pago === null) {
            return;
        }
        $s = $this->leer((int) $pago['id_empresa']);
        if ($s === null || $s['estado'] !== self::ACTIVA || (string) $s['periodo_inicio'] !== (string) $pago['periodo_inicio']) {
            return;
        }

        $this->cambiar($s, [
            'estado' => self::POR_PAGAR,
            'periodo_fin' => $pago['periodo_inicio'],
            'gracia_hasta' => $this->masDias(date('Y-m-d H:i:s'), $this->diasGracia()),
        ], 'pago_revertido', 'Se deshizo el pago del ' . $this->fechaTexto((string) $pago['periodo_inicio']) . '.', $idPago);
    }

    /**
     * Cambió el plan o los adicionales: el cobro que aún no se paga se corrige al precio nuevo.
     *
     * @param array<string, mixed>|null $plan
     */
    public function actualizarCobro(int $idEmpresa, ?array $plan = null): void
    {
        if (! self::disponible() || $idEmpresa <= 0) {
            return;
        }

        $s = $this->leer($idEmpresa);
        $cobro = $this->cobroMensual($idEmpresa, $plan);
        if ($s !== null && (int) ($s['id_plan'] ?? 0) !== (int) $cobro['id_plan'] && $cobro['id_plan'] > 0) {
            $s = $this->cambiar($s, ['id_plan' => $cobro['id_plan']], 'plan', 'Cambió al plan ' . ($cobro['plan'] ?: '#' . $cobro['id_plan']) . '.');
        }

        if ($cobro['colaborador'] && $s !== null && $s['estado'] !== self::ACTIVA) {
            $this->activarColaborador($s);

            return;
        }

        $abierto = $this->cobroAbierto($idEmpresa);
        if ($abierto === null) {
            return;
        }
        $ahora = date('Y-m-d H:i:s');
        if ($cobro['monto'] > 0) {
            db_connect()->table('pago')->where('id', $abierto['id'])->update([
                'id_plan' => $cobro['id_plan'] ?: null,
                'monto' => $cobro['monto'],
                'moneda' => $cobro['moneda'],
                'updated_at' => $ahora,
            ]);
            EstadoCuenta::olvidar($idEmpresa);

            return;
        }

        db_connect()->table('pago')->where('id', $abierto['id'])->update(['estado' => 'anulado', 'updated_at' => $ahora]);
        if ($s !== null && in_array($s['estado'], [self::POR_PAGAR, self::SUSPENDIDA], true)) {
            $inicio = (string) ($abierto['periodo_inicio'] ?? '') ?: $ahora;
            if (strtotime(self::sumarMeses($inicio)) <= time()) {
                $inicio = $ahora;
            }
            $this->cambiar($s, [
                'estado' => self::ACTIVA,
                'periodo_inicio' => $inicio,
                'periodo_fin' => self::sumarMeses($inicio),
                'gracia_hasta' => null,
                'suspendida_at' => null,
                'motivo' => null,
            ], 'activada', 'El plan quedó sin costo: no hay nada que pagar.', (int) $abierto['id']);
        }
        EstadoCuenta::olvidar($idEmpresa);
    }

    /** Pasó a colaborador: sin prueba ni deuda, queda activa y se renueva sola sin cobro. @param array<string, mixed> $s */
    private function activarColaborador(array $s): void
    {
        $ahora = date('Y-m-d H:i:s');
        $abierto = $this->cobroAbierto((int) $s['id_empresa']);
        if ($abierto !== null) {
            db_connect()->table('pago')->where('id', $abierto['id'])->update(['estado' => 'anulado', 'updated_at' => $ahora]);
        }
        $estabaBloqueada = in_array($s['estado'], self::BLOQUEADAS, true);
        $this->cambiar($s, [
            'estado' => self::ACTIVA,
            'periodo_inicio' => $ahora,
            'periodo_fin' => self::sumarMeses($ahora),
            'gracia_hasta' => null,
            'suspendida_at' => null,
            'cancelada_at' => null,
            'motivo' => null,
            'renovar' => 1,
        ], 'colaborador', 'Pasó al plan colaborador: todo incluido y sin cobro.', $abierto === null ? null : (int) $abierto['id']);
        if ($estabaBloqueada) {
            $this->avisar((int) $s['id_empresa'], 'reactivada');
        }
    }

    // ───────────────────────── lo que ve la empresa ─────────────────────────

    /** @return array<string, mixed> */
    public function estadoPublico(int $idEmpresa): array
    {
        $s = $this->sincronizar($idEmpresa);
        if ($s === null) {
            return EstadoCuenta::sinCobro();
        }

        $estado = (string) $s['estado'];
        $cambio = new CambioMoneda();
        $abierto = in_array($estado, [self::POR_PAGAR, self::SUSPENDIDA], true) ? $this->cobroAbierto($idEmpresa) : null;
        $pago = $abierto === null ? null : $cambio->aplicarPago([
            'id' => (int) $abierto['id'],
            'monto' => (float) $abierto['monto'],
            'moneda' => (string) $abierto['moneda'],
            'periodo' => (string) $abierto['periodo'],
            'periodo_inicio' => $abierto['periodo_inicio'] ?? null,
            'periodo_fin' => $abierto['periodo_fin'] ?? null,
            'vencimiento' => $s['gracia_hasta'] ?? $abierto['vencimiento'] ?? null,
        ], $idEmpresa);

        $proximaFecha = match ($estado) {
            self::PRUEBA => $s['prueba_fin'],
            self::ACTIVA => (int) $s['renovar'] === 1 ? $s['periodo_fin'] : null,
            default => null,
        };
        $proximo = null;
        if ($proximaFecha !== null) {
            $cobro = $this->cobroMensual($idEmpresa);
            if ($cobro['monto'] > 0) {
                $proximo = $cambio->aplicarPago(['fecha' => $proximaFecha, 'monto' => $cobro['monto'], 'moneda' => $cobro['moneda']], $idEmpresa);
            }
        }

        $hasta = match ($estado) {
            self::PRUEBA => $s['prueba_fin'],
            self::ACTIVA => $s['periodo_fin'],
            self::POR_PAGAR => $s['gracia_hasta'],
            default => null,
        };

        return [
            'estado' => $estado,
            'prueba_hasta' => $s['prueba_fin'],
            'dias_restantes' => $this->diasHasta($hasta),
            'periodo_inicio' => $s['periodo_inicio'],
            'periodo_fin' => $s['periodo_fin'],
            'gracia_hasta' => $s['gracia_hasta'],
            'renovar' => (int) $s['renovar'] === 1,
            'suspendida_at' => $s['suspendida_at'],
            'cancelada_at' => $s['cancelada_at'],
            'motivo' => $s['motivo'],
            'pago' => $pago,
            'proximo_cobro' => $proximo,
        ];
    }

    /** El administrador apaga o vuelve a prender la renovación automática. */
    public function cambiarRenovacion(bool $renovar): array
    {
        Autorizacion::exigirAdministradorEmpresa();
        $idEmpresa = Autorizacion::idEmpresaSesion();
        $s = $this->sincronizar($idEmpresa);
        if ($s === null) {
            throw new \Exception('Tu cuenta no tiene una suscripción que cambiar.');
        }
        if (in_array($s['estado'], self::BLOQUEADAS, true)) {
            throw new \Exception('Primero paga para reactivar la cuenta.');
        }

        if ((int) $s['renovar'] !== ($renovar ? 1 : 0)) {
            $this->cambiar($s, ['renovar' => $renovar ? 1 : 0], $renovar ? 'renovacion_activada' : 'renovacion_cancelada', $renovar
                ? 'El administrador volvió a activar la renovación.'
                : 'El administrador canceló la renovación. Sigue activa hasta que termine lo pagado.');
        }

        return $this->estadoPublico($idEmpresa);
    }

    // ───────────────────────── lo que hace el dueño ─────────────────────────

    /** @return array<string, mixed> */
    public function detalleOperador(int $idEmpresa): array
    {
        Autorizacion::exigirOperadorPlataforma();
        $this->exigirCliente($idEmpresa);
        $this->sincronizar($idEmpresa);

        $eventos = db_connect()->table('suscripcion_evento')
            ->where('id_empresa', $idEmpresa)
            ->orderBy('id', 'DESC')
            ->limit(40)
            ->get()->getResultArray();

        return [
            'estado' => $this->estadoPublico($idEmpresa),
            'cobro_mensual' => $this->cobroMensual($idEmpresa),
            'dias_gracia' => $this->diasGracia(),
            'eventos' => array_map(static fn (array $fila): array => [
                'id' => (int) $fila['id'],
                'tipo' => (string) $fila['tipo'],
                'detalle' => $fila['detalle'],
                'id_pago' => (int) ($fila['id_pago'] ?? 0) ?: null,
                'fecha' => $fila['created_at'],
            ], $eventos),
        ];
    }

    /** @param array<string, mixed> $datos */
    public function accionOperador(int $idEmpresa, string $accion, array $datos): array
    {
        Autorizacion::exigirOperadorPlataforma();
        $this->exigirCliente($idEmpresa);
        $s = $this->sincronizar($idEmpresa);
        if ($s === null) {
            throw new \Exception('No encontramos esa empresa.');
        }

        match ($accion) {
            'extender-prueba' => $this->extenderPrueba($s, (int) ($datos['dias'] ?? 0)),
            'pagar' => $this->pagarAhora($s, $datos),
            'suspender' => $this->suspenderAMano($s, trim((string) ($datos['motivo'] ?? ''))),
            'reactivar' => $this->reactivar($s, (int) ($datos['dias'] ?? $this->diasGracia())),
            'cancelar' => $this->cancelar($s, filter_var($datos['inmediato'] ?? false, FILTER_VALIDATE_BOOLEAN)),
            'renovacion' => $this->cambiar($s, ['renovar' => filter_var($datos['renovar'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0], 'renovacion', 'El dueño cambió la renovación automática.'),
            default => throw new \Exception('Acción no válida.'),
        };

        return $this->detalleOperador($idEmpresa);
    }

    /** @param array<string, mixed> $s */
    private function extenderPrueba(array $s, int $dias): void
    {
        if ($dias < 1 || $dias > 90) {
            throw new \Exception('Elige entre 1 y 90 días.');
        }

        $desde = $s['estado'] === self::PRUEBA && $this->despuesDeHoy($s['prueba_fin']) ? (string) $s['prueba_fin'] : date('Y-m-d H:i:s');
        $fin = $this->masDias($desde, $dias);
        $estabaBloqueada = in_array($s['estado'], self::BLOQUEADAS, true);
        $this->cambiar($s, [
            'estado' => self::PRUEBA,
            'prueba_inicio' => $s['prueba_inicio'] ?? date('Y-m-d H:i:s'),
            'prueba_fin' => $fin,
            'gracia_hasta' => null,
            'suspendida_at' => null,
            'cancelada_at' => null,
            'motivo' => null,
        ], 'prueba_extendida', 'El dueño dio ' . $dias . ' días más de prueba, hasta el ' . $this->fechaTexto($fin) . '.');
        if ($estabaBloqueada) {
            $this->avisar((int) $s['id_empresa'], 'reactivada');
        }
    }

    /**
     * Registra a mano un pago (transferencia, Yape…): paga el cobro abierto o, si no hay, el siguiente periodo.
     *
     * @param array<string, mixed> $s
     * @param array<string, mixed> $datos
     */
    private function pagarAhora(array $s, array $datos): void
    {
        $idEmpresa = (int) $s['id_empresa'];
        $abierto = $this->cobroAbierto($idEmpresa);
        $ahora = date('Y-m-d H:i:s');
        $cambios = [
            'estado' => 'pagado',
            'pagado_at' => $ahora,
            'metodo' => trim((string) ($datos['metodo'] ?? '')) ?: 'manual',
            'referencia' => trim((string) ($datos['referencia'] ?? '')) ?: null,
            'nota' => trim((string) ($datos['nota'] ?? '')) ?: null,
            'origen' => 'manual',
            'updated_at' => $ahora,
        ];

        if ($abierto !== null) {
            db_connect()->table('pago')->where('id', $abierto['id'])->update($cambios);
            $this->aplicarPago((int) $abierto['id']);

            return;
        }

        $cobro = $this->cobroMensual($idEmpresa);
        $monto = isset($datos['monto']) && (float) $datos['monto'] > 0 ? round((float) $datos['monto'], 2) : $cobro['monto'];
        if ($monto <= 0) {
            throw new \Exception('Este plan no tiene costo: no hay nada que cobrar.');
        }
        db_connect()->table('pago')->insert($cambios + [
            'id_empresa' => $idEmpresa,
            'id_plan' => $cobro['id_plan'] ?: null,
            'periodo' => date('Y-m'),
            'monto' => $monto,
            'moneda' => $cobro['moneda'],
            'tipo' => 'manual',
            'vencimiento' => date('Y-m-d'),
            'created_at' => $ahora,
        ]);
        $this->aplicarPago((int) db_connect()->insertID());
    }

    /** @param array<string, mixed> $s */
    private function suspenderAMano(array $s, string $motivo): void
    {
        if (in_array($s['estado'], self::BLOQUEADAS, true)) {
            throw new \Exception('La cuenta ya está suspendida.');
        }
        $motivo = mb_substr($motivo !== '' ? $motivo : 'Suspendida por Belly', 0, 190);
        $this->cambiar($s, [
            'estado' => self::SUSPENDIDA,
            'suspendida_at' => date('Y-m-d H:i:s'),
            'motivo' => $motivo,
        ], 'suspendida', 'El dueño suspendió la cuenta: ' . $motivo . '.');
        $this->avisarBloqueo((int) $s['id_empresa']);
    }

    /**
     * Quita la suspensión: si aún cubre un periodo pagado vuelve a activa;
     * si debe, vuelve a «por pagar» con unos días nuevos para pagar.
     *
     * @param array<string, mixed> $s
     */
    private function reactivar(array $s, int $dias): void
    {
        if (! in_array($s['estado'], self::BLOQUEADAS, true)) {
            throw new \Exception('La cuenta no está suspendida.');
        }
        $dias = max(1, min(30, $dias));
        $idEmpresa = (int) $s['id_empresa'];

        if ($this->despuesDeHoy($s['periodo_fin']) && $this->cobroAbierto($idEmpresa) === null) {
            $this->cambiar($s, ['estado' => self::ACTIVA, 'suspendida_at' => null, 'cancelada_at' => null, 'motivo' => null, 'renovar' => 1], 'reactivada', 'El dueño reactivó la cuenta.');
        } else {
            $gracia = $this->masDias(date('Y-m-d H:i:s'), $dias);
            $abierto = $this->cobroAbierto($idEmpresa);
            if ($abierto !== null) {
                db_connect()->table('pago')->where('id', $abierto['id'])->update([
                    'estado' => 'pendiente',
                    'vencimiento' => date('Y-m-d', strtotime($gracia)),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
            $this->cambiar($s, [
                'estado' => self::POR_PAGAR,
                'gracia_hasta' => $gracia,
                'suspendida_at' => null,
                'cancelada_at' => null,
                'motivo' => null,
                'renovar' => 1,
            ], 'reactivada', 'El dueño reactivó la cuenta. Tiene hasta el ' . $this->fechaTexto($gracia) . ' para pagar.');
            $this->sincronizar($idEmpresa);
        }
        $this->avisar($idEmpresa, 'reactivada');
    }

    /** @param array<string, mixed> $s */
    private function cancelar(array $s, bool $inmediato): void
    {
        if (! $inmediato) {
            $this->cambiar($s, ['renovar' => 0], 'renovacion_cancelada', 'El dueño canceló la renovación: termina al final del periodo.');

            return;
        }
        if ($s['estado'] === self::CANCELADA) {
            throw new \Exception('La cuenta ya está cancelada.');
        }

        $abierto = $this->cobroAbierto((int) $s['id_empresa']);
        if ($abierto !== null) {
            db_connect()->table('pago')->where('id', $abierto['id'])->update(['estado' => 'anulado', 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $this->cambiar($s, [
            'estado' => self::CANCELADA,
            'cancelada_at' => date('Y-m-d H:i:s'),
            'renovar' => 0,
            'motivo' => 'Cancelada por Belly',
        ], 'cancelada', 'El dueño canceló la cuenta hoy.');
        $this->avisarBloqueo((int) $s['id_empresa']);
    }

    // ───────────────────────── internos ─────────────────────────

    /**
     * Crea (o corrige) el cobro del periodo que empieza en $inicio y deja la cuenta «por pagar».
     * Si el plan no cuesta nada, el periodo se renueva solo.
     *
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    private function abrirCobro(array $s, string $inicio, string $tipo): array
    {
        $idEmpresa = (int) $s['id_empresa'];
        $cobro = $this->cobroMensual($idEmpresa);

        if ($cobro['monto'] <= 0) {
            if (strtotime(self::sumarMeses($inicio)) <= time()) {
                $inicio = date('Y-m-d H:i:s');
            }
            $fin = self::sumarMeses($inicio);

            return $this->cambiar($s, [
                'estado' => self::ACTIVA,
                'periodo_inicio' => $inicio,
                'periodo_fin' => $fin,
                'gracia_hasta' => null,
            ], $tipo === 'alta' ? 'activada' : 'renovada', 'Plan sin costo: activo hasta el ' . $this->fechaTexto($fin) . '.');
        }

        $fin = self::sumarMeses($inicio);
        $gracia = $s['estado'] === self::POR_PAGAR && ! empty($s['gracia_hasta'])
            ? (string) $s['gracia_hasta']
            : $this->masDias($inicio, $this->diasGracia());
        $ahora = date('Y-m-d H:i:s');
        $datos = [
            'id_plan' => $cobro['id_plan'] ?: null,
            'periodo' => date('Y-m', strtotime($inicio)),
            'periodo_inicio' => $inicio,
            'periodo_fin' => $fin,
            'monto' => $cobro['monto'],
            'moneda' => $cobro['moneda'],
            'tipo' => $tipo,
            'vencimiento' => date('Y-m-d', strtotime($gracia)),
            'updated_at' => $ahora,
        ];

        $db = db_connect();
        $abierto = $this->cobroAbierto($idEmpresa);
        if ($abierto !== null) {
            $db->table('pago')->where('id', $abierto['id'])->update($datos + ['estado' => 'pendiente']);
            $idPago = (int) $abierto['id'];
        } else {
            $db->table('pago')->insert($datos + [
                'id_empresa' => $idEmpresa,
                'estado' => 'pendiente',
                'origen' => 'sistema',
                'created_at' => $ahora,
            ]);
            $idPago = (int) $db->insertID();
        }

        return $this->cambiar($s, ['estado' => self::POR_PAGAR, 'gracia_hasta' => $gracia], 'cobro', sprintf(
            '%s de %s %s por el periodo del %s al %s. Tiene hasta el %s para pagar.',
            $tipo === 'alta' ? 'Terminó la prueba: primer cobro' : 'Renovación',
            $cobro['moneda'],
            number_format($cobro['monto'], 2),
            $this->fechaTexto($inicio),
            $this->fechaTexto($fin),
            $this->fechaTexto($gracia)
        ), $idPago);
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    private function suspenderPorFaltaDePago(array $s): array
    {
        $idEmpresa = (int) $s['id_empresa'];
        $abierto = $this->cobroAbierto($idEmpresa);
        if ($abierto !== null) {
            db_connect()->table('pago')->where('id', $abierto['id'])->update(['estado' => 'vencido', 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $s = $this->cambiar($s, [
            'estado' => self::SUSPENDIDA,
            'suspendida_at' => $s['gracia_hasta'],
            'motivo' => 'Falta de pago',
        ], 'suspendida', 'Pasó la fecha límite sin pago: la cuenta se suspendió.', $abierto === null ? null : (int) $abierto['id']);
        $this->avisarBloqueo($idEmpresa);

        return $s;
    }

    /** @param array<string, mixed> $s */
    private function inicioSiguiente(array $s): string
    {
        foreach (['periodo_fin', 'prueba_fin'] as $campo) {
            if (! empty($s[$campo])) {
                return (string) $s[$campo];
            }
        }

        return date('Y-m-d H:i:s');
    }

    /** El cobro que falta pagar (pendiente, o vencido si la cuenta ya se suspendió). */
    private function cobroAbierto(int $idEmpresa): ?array
    {
        return db_connect()->table('pago')
            ->where('id_empresa', $idEmpresa)
            ->whereIn('estado', ['pendiente', 'vencido'])
            ->orderBy('id', 'DESC')
            ->get()->getRowArray();
    }

    private function pagadoDelMes(int $idEmpresa): ?array
    {
        return db_connect()->table('pago')
            ->where('id_empresa', $idEmpresa)
            ->where('estado', 'pagado')
            ->where('periodo', date('Y-m'))
            ->orderBy('id', 'DESC')
            ->get()->getRowArray();
    }

    /**
     * Plan + adicionales, en la moneda del plan.
     *
     * @param array<string, mixed>|null $plan
     * @return array{monto: float, moneda: string, id_plan: int, plan: string, colaborador: bool}
     */
    private function cobroMensual(int $idEmpresa, ?array $plan = null): array
    {
        $plan ??= cupo()->planBase($idEmpresa);
        $moneda = (string) ($plan['moneda'] ?? 'PEN');
        $colaborador = ! empty($plan['colaborador']);
        $monto = $colaborador ? 0.0 : (float) ($plan['precio_mensual'] ?? 0) + (new AdicionalUseCase())->montoMensual($idEmpresa, $moneda);

        return [
            'monto' => round($monto, 2),
            'moneda' => $moneda,
            'id_plan' => (int) ($plan['id'] ?? 0),
            'plan' => (string) ($plan['nombre'] ?? ''),
            'colaborador' => $colaborador,
        ];
    }

    private function leer(int $idEmpresa): ?array
    {
        return db_connect()->table('suscripcion')->where('id_empresa', $idEmpresa)->get()->getRowArray();
    }

    /** @param array<string, mixed> $fila */
    private function insertar(array $fila, string $tipo, string $detalle): void
    {
        $ahora = date('Y-m-d H:i:s');
        db_connect()->table('suscripcion')->insert($fila + ['renovar' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]);
        $this->registrarEvento((int) $fila['id_empresa'], $tipo, $detalle);
        $this->espejarPrueba((int) $fila['id_empresa'], $fila);
        EstadoCuenta::olvidar((int) $fila['id_empresa']);
        cache()->delete(self::CACHE_BLOQUEADAS);
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $cambios
     * @return array<string, mixed>
     */
    private function cambiar(array $s, array $cambios, string $tipo, string $detalle, ?int $idPago = null): array
    {
        $idEmpresa = (int) $s['id_empresa'];
        db_connect()->table('suscripcion')->where('id', $s['id'])->update($cambios + ['updated_at' => date('Y-m-d H:i:s')]);
        $this->registrarEvento($idEmpresa, $tipo, $detalle, $idPago);
        $this->espejarPrueba($idEmpresa, $cambios);
        EstadoCuenta::olvidar($idEmpresa);
        cache()->delete(self::CACHE_BLOQUEADAS);

        return array_merge($s, $cambios);
    }

    private function registrarEvento(int $idEmpresa, string $tipo, string $detalle, ?int $idPago = null): void
    {
        $idUsuario = null;
        try {
            $usuario = Autorizacion::usuario();
            $idUsuario = $usuario !== null ? (int) $usuario->id : null;
        } catch (\Throwable) {
        }

        db_connect()->table('suscripcion_evento')->insert([
            'id_empresa' => $idEmpresa,
            'tipo' => $tipo,
            'detalle' => mb_substr($detalle, 0, 255),
            'id_pago' => $idPago,
            'id_usuario' => $idUsuario ?: null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** empresa.prueba_hasta se sigue leyendo en otras pantallas: queda igual a la suscripción. */
    private function espejarPrueba(int $idEmpresa, array $cambios): void
    {
        if (array_key_exists('prueba_fin', $cambios) && db_connect()->fieldExists('prueba_hasta', 'empresa')) {
            db_connect()->table('empresa')->where('id', $idEmpresa)->update(['prueba_hasta' => $cambios['prueba_fin']]);
        }
    }

    /** Suspendida o cancelada: los asesores conectados salen al instante; el admin queda en Membresía. */
    private function avisarBloqueo(int $idEmpresa): void
    {
        $this->avisar($idEmpresa, 'suspendida');
    }

    private function avisar(int $idEmpresa, string $motivo): void
    {
        try {
            helper('socket');
            \SocketHelper::avisarCuenta($idEmpresa, $motivo);
        } catch (\Throwable $e) {
            log_message('warning', '[SUSCRIPCION] No se pudo avisar por socket: ' . $e->getMessage());
        }
    }

    private function exigirCliente(int $idEmpresa): void
    {
        if (Autorizacion::esEmpresaDueño($idEmpresa)) {
            throw new \Exception('El dueño no es una empresa del CRM.');
        }
        if (db_connect()->table('empresa')->where('id', $idEmpresa)->countAllResults() === 0) {
            throw new \Exception('No encontramos esa empresa.');
        }
    }

    private function diasGracia(): int
    {
        return config(\Belly\Config\Plataforma::class)->diasGracia();
    }

    private function llego(mixed $fecha): bool
    {
        return $fecha !== null && $fecha !== '' && strtotime((string) $fecha) <= time();
    }

    private function despuesDeHoy(mixed $fecha): bool
    {
        return $fecha !== null && $fecha !== '' && strtotime((string) $fecha) > time();
    }

    private function masDias(string $desde, int $dias): string
    {
        return date('Y-m-d H:i:s', strtotime($desde . ' +' . $dias . ' days'));
    }

    private function diasHasta(mixed $fecha): int
    {
        if ($fecha === null || $fecha === '') {
            return 0;
        }

        return max(0, (int) ceil((strtotime((string) $fecha) - time()) / 86400));
    }

    private function fechaTexto(string $fecha): string
    {
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $ts = strtotime($fecha);

        return $ts === false ? $fecha : date('j', $ts) . ' ' . $meses[(int) date('n', $ts) - 1] . ' ' . date('Y', $ts);
    }
}
