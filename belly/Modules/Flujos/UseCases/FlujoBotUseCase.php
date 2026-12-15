<?php

namespace Belly\Flujos\UseCases;

use Belly\Flujos\Domain\AccionesConversacion;
use Belly\Flujos\Domain\CatalogoVivo;
use Belly\Flujos\Domain\EnviadorMensajes;
use Belly\Flujos\Domain\MotorFlujo;
use Belly\Flujos\Entities\FlujoEntity;
use Belly\Flujos\Entities\FlujoSesionEntity;
use Belly\Flujos\Models\FlujoModel;
use Belly\Flujos\Models\FlujoSesionModel;
use Belly\Flujos\Services\AccionesCrm;
use Belly\Flujos\Services\EnviadorWhatsapp;
use Belly\Flujos\Services\TurnosCrm;
use Belly\Services\ContextoEmpresa;
use CodeIgniter\Database\RawSql;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Bot en vivo: recibe cada mensaje entrante, decide si arranca o continúa un flujo
 * y envía las respuestas. Todo corre dentro del contexto de la empresa del webhook.
 * También retoma los flujos que estaban esperando (pasos «Esperar» y «sin respuesta»).
 */
class FlujoBotUseCase
{
    /** Tiempo máximo (segundos) que una sola petición puede dormir por las pausas «escribiendo…». */
    private const PRESUPUESTO_PAUSAS = 12;

    /** Datos que el bot siempre tiene; no aportan al resumen del asesor. */
    private const VARIABLES_DEL_SISTEMA = ['fecha', 'hora', 'ultimo_mensaje', 'ultima_opcion', 'nombre', 'nombre_completo', 'telefono', 'asesor'];

    private FlujoModel $flujos;
    private FlujoSesionModel $sesiones;
    private MotorFlujo $motor;
    private EnviadorMensajes $enviador;
    private AccionesConversacion $acciones;

    public function __construct(
        ?FlujoModel $flujos = null,
        ?FlujoSesionModel $sesiones = null,
        ?MotorFlujo $motor = null,
        ?EnviadorMensajes $enviador = null,
        ?AccionesConversacion $acciones = null
    ) {
        $this->flujos = $flujos ?? new FlujoModel();
        $this->sesiones = $sesiones ?? new FlujoSesionModel();
        $this->motor = $motor ?? new MotorFlujo(new TurnosCrm());
        $this->enviador = $enviador ?? new EnviadorWhatsapp();
        $this->acciones = $acciones ?? new AccionesCrm();
    }

    /**
     * Lo que el bot recogió en esta conversación, para que el asesor no tenga que leer todo el chat.
     *
     * @return array{flujo:string, estado:string, ruta:list<string>, datos:list<array{clave:string, valor:string}>, actualizado:?string}|null
     */
    public function resumenDeConversacion(int $idConversacion): ?array
    {
        helper('vip2system');
        $idEmpresa = (int) (id_empresa_sesion() ?? 0);
        $existe = $idEmpresa > 0 && db_connect()->table('conversacion')->where('id', $idConversacion)->where('id_empresa', $idEmpresa)->countAllResults() > 0;

        $sesion = $existe ? $this->sesiones->where('id_conversacion', $idConversacion)->orderBy('id', 'DESC')->first() : null;
        if (! $sesion instanceof FlujoSesionEntity) {
            return null;
        }

        $flujo = $this->flujos->withDeleted()->find((int) $sesion->id_flujo);
        $variables = (array) $sesion->variables;
        $ruta = (string) ($variables[MotorFlujo::VARIABLE_RUTA] ?? '');

        $datos = [];
        foreach ($variables as $clave => $valor) {
            $clave = (string) $clave;
            if (! is_scalar($valor) || trim((string) $valor) === '' || str_starts_with($clave, '_') || in_array($clave, self::VARIABLES_DEL_SISTEMA, true)) {
                continue;
            }
            $datos[] = ['clave' => $clave, 'valor' => mb_substr((string) $valor, 0, 300)];
        }

        return [
            'flujo' => $flujo instanceof FlujoEntity ? $flujo->nombre : 'Flujo eliminado',
            'estado' => (string) $sesion->estado,
            'ruta' => $ruta === '' ? [] : explode(MotorFlujo::SEPARADOR_RUTA, $ruta),
            'datos' => $datos,
            'actualizado' => $sesion->updated_at?->format('c') ?? $sesion->created_at?->format('c'),
        ];
    }

    /**
     * @param string $respuestaId Id del botón o fila que tocó el cliente (vacío si escribió).
     * @param bool $forzar El reparto pidió usar respuestas automáticas. Solo así arranca un flujo nuevo.
     * @param int|null $idFlujoForzado Flujo concreto elegido en el reparto (null = el activo más antiguo).
     */
    public function alRecibirMensaje(
        int $idConversacion,
        string $texto,
        string $respuestaId,
        bool $esPrimerMensaje,
        bool $forzar = false,
        ?int $idFlujoForzado = null
    ): void {
        helper('vip2system');
        $idEmpresa = id_empresa_sesion();
        if ($idEmpresa === null || $idConversacion <= 0) {
            return;
        }

        /** @var list<FlujoEntity> $activos */
        $activos = $this->flujos->where('activo', 1)->orderBy('id', 'ASC')->findAll();
        if ($activos === [] && ! $forzar) {
            return;
        }

        $this->conBloqueo($idConversacion, function () use ($idEmpresa, $idConversacion, $texto, $respuestaId, $activos, $forzar, $idFlujoForzado): void {
            $ultima = $this->sesiones->where('id_conversacion', $idConversacion)->orderBy('id', 'DESC')->first();

            // Si el reparto fuerza el bot en un chat nuevo, no bloqueamos por sesiones viejas (van en otra conversación).
            if ($ultima instanceof FlujoSesionEntity && in_array($ultima->estado, ['derivada', 'esperando'], true) && ! $forzar) {
                return; // Lo atiende una persona, o el bot está en una espera programada.
            }

            $ahora = $this->ahora();
            $entrada = ['texto' => $texto, 'respuesta_id' => $respuestaId !== '' ? $respuestaId : null];

            if ($ultima instanceof FlujoSesionEntity && $ultima->estado === 'activa' && ! $forzar) {
                $flujo = $this->buscarActivo($activos, (int) $ultima->id_flujo);
                if ($flujo !== null) {
                    $definicion = CatalogoVivo::refrescar((array) $flujo->definicion, (int) $idEmpresa);
                    $resultado = $this->motor->continuar($definicion, $this->estadoDe($ultima), $entrada, $ahora);
                    $this->guardarSesion($ultima, $resultado['estado']);
                    $this->enviarTodos($idConversacion, $resultado['mensajes']);

                    return;
                }
                // Pausado: no contestamos, pero la espera y el «sin respuesta» siguen agendados.
                // Solo se cierra si el flujo ya no existe.
                if ($this->flujoSigueExistiendo((int) $ultima->id_flujo)) {
                    return;
                }
                $this->sesiones->update($ultima->id, ['estado' => 'terminada', 'nodo_actual' => null, 'reanudar_at' => null]);
            }

            // Quién atiende un chat nuevo lo decide Reparto. El flujo no se enciende solo.
            if (! $forzar) {
                return;
            }

            $flujo = $this->flujoParaArrancar($activos, $idFlujoForzado);
            if ($flujo === null) {
                return;
            }

            $definicion = CatalogoVivo::refrescar((array) $flujo->definicion, (int) $idEmpresa);
            $resultado = $this->motor->iniciar($definicion, $this->variablesDelCliente($idConversacion, $texto), $ahora);
            $nueva = new FlujoSesionEntity([
                'id_empresa' => $idEmpresa,
                'id_flujo' => $flujo->id,
                'id_conversacion' => $idConversacion,
            ]);
            $this->guardarSesion($nueva, $resultado['estado']);
            $this->enviarTodos($idConversacion, $resultado['mensajes']);
        });
    }

    /** Un asesor escribió en el chat: el bot deja de contestar en esa conversación. */
    public function pausarPorAsesor(int $idConversacion): void
    {
        $this->sesiones
            ->where('id_conversacion', $idConversacion)
            ->whereIn('estado', ['activa', 'esperando'])
            ->set(['estado' => 'derivada', 'nodo_actual' => null, 'reanudar_at' => null])
            ->update();
    }

    /**
     * Retoma los flujos cuya espera ya terminó (todas las empresas).
     * Lo llama un proceso en segundo plano cada pocos segundos.
     *
     * @return int cuántas conversaciones se retomaron
     */
    public function procesarPendientes(int $limite = 50): int
    {
        $consulta = db_connect()->table('flujo_sesion')
            ->select('id, id_empresa')
            ->whereIn('estado', ['activa', 'esperando'])
            ->where('reanudar_at IS NOT NULL', null, false)
            ->where('reanudar_at <= NOW()', null, false)
            ->orderBy('reanudar_at', 'ASC')
            ->limit($limite);
        $bloqueadas = \Belly\Configuracion\UseCases\SuscripcionUseCase::idsBloqueadas();
        if ($bloqueadas !== []) {
            $consulta->whereNotIn('id_empresa', $bloqueadas);
        }
        $pendientes = $consulta->get()->getResultArray();

        $hechos = 0;
        foreach ($pendientes as $fila) {
            try {
                $hechos += ContextoEmpresa::ejecutarComo(
                    (int) $fila['id_empresa'],
                    fn (): int => $this->retomarSesion((int) $fila['id'])
                );
            } catch (\Throwable $e) {
                log_message('error', '[BOT] No se pudo retomar la sesión ' . $fila['id'] . ': ' . $e->getMessage());
                $this->sesiones->update((int) $fila['id'], ['reanudar_at' => null]);
            }
        }

        return $hechos;
    }

    // ───────────────────────── internos ─────────────────────────

    private function retomarSesion(int $idSesion): int
    {
        $sesion = $this->sesiones->find($idSesion);
        if (! $sesion instanceof FlujoSesionEntity) {
            return 0;
        }

        $hecho = 0;
        $this->conBloqueo((int) $sesion->id_conversacion, function () use ($idSesion, &$hecho): void {
            // Se vuelve a leer ya con el bloqueo: el cliente pudo responder mientras tanto.
            $sesion = $this->sesiones
                ->where('id', $idSesion)
                ->whereIn('estado', ['activa', 'esperando'])
                ->where('reanudar_at IS NOT NULL', null, false)
                ->where('reanudar_at <= NOW()', null, false)
                ->first();
            if (! $sesion instanceof FlujoSesionEntity) {
                return;
            }

            $flujo = $this->flujos->withDeleted()->find((int) $sesion->id_flujo);
            if (! $flujo instanceof FlujoEntity || $flujo->deleted_at !== null) {
                $this->sesiones->update($sesion->id, ['estado' => 'terminada', 'nodo_actual' => null, 'reanudar_at' => null]);

                return;
            }
            // En pausa no se manda todavía: la hora queda guardada y sale cuando se vuelva a activar.
            if (! $flujo->activo) {
                return;
            }

            $definicion = CatalogoVivo::refrescar((array) $flujo->definicion, (int) $sesion->id_empresa);
            $resultado = $this->motor->reanudar($definicion, $this->estadoDe($sesion), $this->ahora());
            $this->guardarSesion($sesion, $resultado['estado']);
            $this->enviarTodos((int) $sesion->id_conversacion, $resultado['mensajes']);
            $hecho = 1;
        });

        return $hecho;
    }

    /** Sigue en la base, aunque esté en pausa. Borrado (soft delete) no cuenta. */
    private function flujoSigueExistiendo(int $idFlujo): bool
    {
        $flujo = $this->flujos->withDeleted()->find($idFlujo);

        return $flujo instanceof FlujoEntity && $flujo->deleted_at === null;
    }

    private function ahora(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(config('App')->appTimezone));
    }

    private function estadoDe(FlujoSesionEntity $sesion): array
    {
        return [
            'estado' => $sesion->estado,
            'nodo' => $sesion->nodo_actual,
            'variables' => (array) $sesion->variables,
            'intentos' => (int) $sesion->intentos,
            'reanudar_en' => null,
        ];
    }

    /** @param list<FlujoEntity> $activos */
    private function buscarActivo(array $activos, int $idFlujo): ?FlujoEntity
    {
        foreach ($activos as $flujo) {
            if ((int) $flujo->id === $idFlujo) {
                return $flujo;
            }
        }

        return null;
    }

    /** @param list<FlujoEntity> $activos */
    private function flujoParaArrancar(array $activos, ?int $idFlujoForzado): ?FlujoEntity
    {
        if ($idFlujoForzado) {
            foreach ($activos as $flujo) {
                if ((int) $flujo->id === $idFlujoForzado) {
                    return $flujo;
                }
            }
            $forzado = $this->flujos->find($idFlujoForzado);
            if ($forzado instanceof FlujoEntity) {
                return $forzado;
            }
        }

        return $activos[0] ?? null;
    }

    private function guardarSesion(FlujoSesionEntity $sesion, array $estado): void
    {
        $segundos = isset($estado['reanudar_en']) ? (int) $estado['reanudar_en'] : 0;

        $datos = [
            'estado' => $estado['estado'],
            'nodo_actual' => $estado['nodo'],
            'intentos' => (int) $estado['intentos'],
            'variables' => json_encode($estado['variables'], JSON_UNESCAPED_UNICODE),
            // Se calcula con el reloj de la base de datos, el mismo con el que luego se compara.
            'reanudar_at' => $segundos > 0 ? new RawSql('DATE_ADD(NOW(), INTERVAL ' . $segundos . ' SECOND)') : null,
        ];

        if (empty($sesion->id)) {
            $this->sesiones->insert($datos + [
                'id_empresa' => $sesion->id_empresa,
                'id_flujo' => $sesion->id_flujo,
                'id_conversacion' => $sesion->id_conversacion,
            ]);

            return;
        }
        $this->sesiones->update($sesion->id, $datos);
    }

    /**
     * Envía los mensajes en orden. Las pausas cortas se respetan (con un tope por petición)
     * y las esperas largas no se envían: las retoma el proceso en segundo plano.
     *
     * @param list<array> $mensajes
     */
    private function enviarTodos(int $idConversacion, array $mensajes): void
    {
        $presupuesto = self::PRESUPUESTO_PAUSAS;
        $asesor = null;

        foreach ($mensajes as $mensaje) {
            $tipo = $mensaje['tipo'] ?? '';

            if ($tipo === 'espera') {
                continue;
            }
            if ($tipo === 'registro') {
                $this->archivarRegistro($idConversacion, $mensaje);
                continue;
            }
            if ($tipo === 'ia') {
                $this->pasarALaIa($idConversacion, isset($mensaje['id_agente']) ? (int) $mensaje['id_agente'] : null);
                break;
            }
            if ($tipo === 'asignar' || $tipo === 'temperatura') {
                $asesor = $this->ejecutarAccion($idConversacion, $mensaje) ?? $asesor;
                continue;
            }
            if (($mensaje['texto'] ?? null) !== null && str_contains((string) $mensaje['texto'], MotorFlujo::MARCA_ASESOR)) {
                $mensaje['texto'] = str_replace(MotorFlujo::MARCA_ASESOR, $asesor ?? 'un asesor de nuestro equipo', $mensaje['texto']);
            }
            if ($tipo === 'pausa') {
                $segundos = min((int) ($mensaje['segundos'] ?? 0), $presupuesto);
                if ($segundos > 0) {
                    sleep($segundos);
                    $presupuesto -= $segundos;
                }
                continue;
            }
            if (service('CostosWhatsappUseCase')->automaticoDebeCallar()) {
                continue;
            }
            if (! $this->enviador->enviar($idConversacion, $mensaje)) {
                break;
            }
        }
    }

    /**
     * Ejecuta una acción del bot en el CRM. Un fallo aquí nunca debe frenar el resto de la conversación.
     *
     * @return string|null nombre del asesor si la acción fue una asignación
     */
    private function ejecutarAccion(int $idConversacion, array $accion): ?string
    {
        try {
            if (($accion['tipo'] ?? '') === 'asignar') {
                return $this->acciones->asignar($idConversacion, $accion);
            }
            $this->acciones->calificar($idConversacion, (string) ($accion['valor'] ?? ''));
        } catch (\Throwable $e) {
            log_message('error', '[BOT] Acción ' . ($accion['tipo'] ?? '?') . ' falló conv=' . $idConversacion . ': ' . $e->getMessage());
        }

        return null;
    }

    /**
     * El flujo terminó en «Pasar a la IA». Si no hay asistente que pueda atender, el chat se queda
     * con la persona que ya lo tenía: el flujo ya cerró, así que nunca contestan los dos.
     */
    private function pasarALaIa(int $idConversacion, ?int $idAgente): void
    {
        $idEmpresa = (int) (id_empresa_sesion() ?? 0);
        if ($idEmpresa <= 0) {
            return;
        }
        try {
            atencion_ia()->delegarDesdeFlujo($idEmpresa, $idConversacion, $idAgente);
        } catch (\Throwable $e) {
            log_message('warning', '[BOT] conv=' . $idConversacion . ' no pasó a la IA, sigue con su asesor: ' . $e->getMessage());
        }
    }

    /** Copia inmutable de lo que respondió el cliente. Si falla, el bot sigue contestando. */
    private function archivarRegistro(int $idConversacion, array $mensaje): void
    {
        try {
            (new RegistroFlujoUseCase())->archivar($idConversacion, $mensaje);
        } catch (\Throwable $e) {
            log_message('error', '[BOT] Registro conv=' . $idConversacion . ': ' . $e->getMessage());
        }
    }

    /** @return array<string, string> */
    private function variablesDelCliente(int $idConversacion, string $texto): array
    {
        $fila = db_connect()->table('conversacion cv')
            ->select('c.telefono, p.nombre, p.nombre_completo')
            ->join('cliente c', 'c.id = cv.id_cliente')
            ->join('cliente_perfil p', 'p.id_cliente = c.id AND p.deleted_at IS NULL', 'left')
            ->where('cv.id', $idConversacion)
            ->get()->getRowArray() ?: [];

        $completo = trim((string) ($fila['nombre_completo'] ?? ''));
        $nombre = trim((string) ($fila['nombre'] ?? ''));
        if ($nombre === '' && $completo !== '') {
            $nombre = explode(' ', $completo)[0];
        }

        return [
            'nombre' => $nombre,
            'nombre_completo' => $completo !== '' ? $completo : $nombre,
            'telefono' => (string) ($fila['telefono'] ?? ''),
            'ultimo_mensaje' => $texto,
        ];
    }

    /** Evita que dos mensajes seguidos del mismo chat avancen el flujo a la vez. */
    private function conBloqueo(int $idConversacion, callable $accion): void
    {
        $db = db_connect();
        $nombre = 'bot_conv_' . $idConversacion;
        $obtenido = (int) ($db->query('SELECT GET_LOCK(?, 5) AS ok', [$nombre])->getRow()->ok ?? 0);
        if ($obtenido !== 1) {
            log_message('warning', '[BOT] No se pudo bloquear la conversación ' . $idConversacion);

            return;
        }

        try {
            $accion();
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)', [$nombre]);
        }
    }
}
