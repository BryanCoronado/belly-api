<?php

namespace Belly\Citas\UseCases;

use Belly\Citas\Models\CitaModel;
use Belly\Crm\Services\ConsultaClientes;
use Belly\Services\Autorizacion;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Agenda de citas por cliente/conversación.
 * Opcionalmente programa un recordatorio WhatsApp antes de la cita
 * reutilizando el módulo Recordatorios (fecha/hora van en el contexto).
 */
class CitaUseCase
{
    private const ESTADOS = ['programada', 'confirmada', 'cancelada', 'cumplida', 'no_asistio'];
    private const MAX_DIAS = 365;

    private BaseConnection $db;
    private ConsultaClientes $consulta;

    public function __construct(?ConsultaClientes $consulta = null)
    {
        $this->db = db_connect();
        $this->consulta = $consulta ?? new ConsultaClientes($this->db);
    }

    /**
     * @param array{id_cliente?:?int,id_conversacion?:?int,desde?:?string,hasta?:?string} $filtros
     * @return list<array<string, mixed>>
     */
    public function listar(array $filtros = []): array
    {
        $builder = (new CitaModel())
            ->select('cita.*, cp.nombre_completo AS cliente_nombre, c.telefono AS cliente_telefono, up.nombres AS creador')
            ->join('cliente c', 'c.id = cita.id_cliente AND c.deleted_at IS NULL', 'left')
            ->join('cliente_perfil cp', 'cp.id_cliente = cita.id_cliente AND cp.deleted_at IS NULL', 'left')
            ->join('usuario_perfil up', 'up.id_usuario = cita.id_usuario AND up.deleted_at IS NULL', 'left')
            ->orderBy('cita.inicio_at', 'ASC')
            ->limit(200);

        if (($filtros['id_cliente'] ?? null) !== null) {
            $builder->where('cita.id_cliente', (int) $filtros['id_cliente']);
        }
        if (($filtros['id_conversacion'] ?? null) !== null) {
            $builder->where('cita.id_conversacion', (int) $filtros['id_conversacion']);
        }
        if (! empty($filtros['desde'])) {
            $builder->where('cita.inicio_at >=', $this->normalizarFecha((string) $filtros['desde'], false));
        }
        if (! empty($filtros['hasta'])) {
            $builder->where('cita.inicio_at <=', $this->normalizarFecha((string) $filtros['hasta'], true));
        }
        if (($filtros['id_cliente'] ?? null) === null && ($filtros['id_conversacion'] ?? null) === null && empty($filtros['desde'])) {
            $builder->where('cita.inicio_at >=', date('Y-m-d 00:00:00'));
            $builder->whereIn('cita.estado', ['programada', 'confirmada']);
        }

        $filas = $builder->findAll();

        return array_map(fn (array $fila) => $this->presentar($fila), $filas);
    }

    /** Plantillas Meta aprobadas (para avisos fuera de la ventana de 24 h). @return list<array<string, mixed>> */
    public function plantillas(int $idApp = 0, int $idConversacion = 0): array
    {
        helper('vip2system');
        if ($idApp === 0 && $idConversacion > 0) {
            $fila = db_connect()->table('conversacion')->select('id_app')
                ->where('id', $idConversacion)->where('id_empresa', (int) (id_empresa_sesion() ?? 0))
                ->get()->getRowArray();
            $idApp = (int) ($fila['id_app'] ?? 0);
        }

        return crm_envios()->plantillas($idApp);
    }

    /** @return array<string, mixed> */
    public function ver(int $id): array
    {
        $fila = (new CitaModel())
            ->select('cita.*, cp.nombre_completo AS cliente_nombre, c.telefono AS cliente_telefono, up.nombres AS creador')
            ->join('cliente c', 'c.id = cita.id_cliente AND c.deleted_at IS NULL', 'left')
            ->join('cliente_perfil cp', 'cp.id_cliente = cita.id_cliente AND cp.deleted_at IS NULL', 'left')
            ->join('usuario_perfil up', 'up.id_usuario = cita.id_usuario AND up.deleted_at IS NULL', 'left')
            ->find($id);
        if (! is_array($fila)) {
            throw new DomainException('No encontramos esa cita.');
        }

        return $this->presentar($fila);
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function crear(array $datos): array
    {
        helper('vip2system');
        $usuario = Autorizacion::usuario();
        if ($usuario === null || (int) ($usuario->id ?? 0) <= 0) {
            throw new DomainException('Inicia sesión para agendar la cita.');
        }

        $idCliente = (int) ($datos['id_cliente'] ?? 0);
        $idConversacion = (int) ($datos['id_conversacion'] ?? 0) ?: null;
        if ($idCliente <= 0 && $idConversacion !== null) {
            $idCliente = $this->clienteDeConversacion($idConversacion);
        }
        if ($idCliente <= 0) {
            throw new DomainException('Indica el cliente de la cita.');
        }
        $this->exigirCliente($idCliente);

        if ($idConversacion !== null) {
            $this->exigirConversacionDelCliente($idConversacion, $idCliente);
        }

        $titulo = trim((string) ($datos['titulo'] ?? 'Cita'));
        if ($titulo === '' || mb_strlen($titulo) > 160) {
            throw new DomainException('Ponle un título a la cita (hasta 160 letras).');
        }

        $inicio = $this->parsearInicio((string) ($datos['inicio_at'] ?? ''));
        $fin = $this->parsearFin($datos['fin_at'] ?? null, $inicio);
        $notas = trim((string) ($datos['notas'] ?? ''));
        if (mb_strlen($notas) > 4000) {
            throw new DomainException('Las notas son demasiado largas.');
        }

        $id = (int) (new CitaModel())->insert([
            'id_empresa' => $this->consulta->idEmpresa(),
            'id_cliente' => $idCliente,
            'id_conversacion' => $idConversacion,
            'id_usuario' => (int) $usuario->id,
            'titulo' => $titulo,
            'notas' => $notas !== '' ? $notas : null,
            'inicio_at' => $inicio->format('Y-m-d H:i:s'),
            'fin_at' => $fin?->format('Y-m-d H:i:s'),
            'estado' => 'programada',
        ]);

        $avisoError = null;
        $avisoMinutos = (int) ($datos['avisar_antes_minutos'] ?? 0);
        if ($avisoMinutos > 0) {
            try {
                $this->programarAviso($id, $avisoMinutos, $datos);
            } catch (DomainException $e) {
                // La cita queda; el aviso es opcional y puede pedirse con plantilla.
                $avisoError = $e->getMessage();
            }
        }

        $cita = $this->ver($id);
        if ($avisoError !== null) {
            $cita['aviso_error'] = $avisoError;
        }

        return $cita;
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function actualizar(int $id, array $datos): array
    {
        $modelo = new CitaModel();
        $fila = $modelo->find($id);
        if (! is_array($fila)) {
            throw new DomainException('No encontramos esa cita.');
        }
        if (in_array((string) $fila['estado'], ['cancelada', 'cumplida'], true)) {
            throw new DomainException('Esa cita ya está cerrada.');
        }

        $cambios = [];
        if (array_key_exists('titulo', $datos)) {
            $titulo = trim((string) $datos['titulo']);
            if ($titulo === '' || mb_strlen($titulo) > 160) {
                throw new DomainException('El título no es válido.');
            }
            $cambios['titulo'] = $titulo;
        }
        if (array_key_exists('notas', $datos)) {
            $notas = trim((string) $datos['notas']);
            if (mb_strlen($notas) > 4000) {
                throw new DomainException('Las notas son demasiado largas.');
            }
            $cambios['notas'] = $notas !== '' ? $notas : null;
        }
        if (! empty($datos['inicio_at'])) {
            $inicio = $this->parsearInicio((string) $datos['inicio_at'], permitirPasado: true);
            $cambios['inicio_at'] = $inicio->format('Y-m-d H:i:s');
            if (array_key_exists('fin_at', $datos)) {
                $cambios['fin_at'] = $this->parsearFin($datos['fin_at'], $inicio)?->format('Y-m-d H:i:s');
            }
        } elseif (array_key_exists('fin_at', $datos)) {
            $inicio = new DateTimeImmutable((string) $fila['inicio_at']);
            $cambios['fin_at'] = $this->parsearFin($datos['fin_at'], $inicio)?->format('Y-m-d H:i:s');
        }
        if (! empty($datos['estado'])) {
            $estado = (string) $datos['estado'];
            if (! in_array($estado, self::ESTADOS, true)) {
                throw new DomainException('Estado de cita no válido.');
            }
            $cambios['estado'] = $estado;
        }

        if ($cambios !== []) {
            $modelo->update($id, $cambios);
        }

        return $this->ver($id);
    }

    /** @return array<string, mixed> */
    public function cancelar(int $id): array
    {
        $modelo = new CitaModel();
        $fila = $modelo->find($id);
        if (! is_array($fila)) {
            throw new DomainException('No encontramos esa cita.');
        }
        if ((string) $fila['estado'] === 'cancelada') {
            return $this->ver($id);
        }

        $modelo->update($id, ['estado' => 'cancelada']);

        $idRecordatorio = (int) ($fila['id_recordatorio'] ?? 0);
        if ($idRecordatorio > 0) {
            try {
                helper('vip2system');
                recordatorios()->cancelar($idRecordatorio);
            } catch (\Throwable) {
                // Si el aviso ya salió o no existe, la cita igual queda cancelada.
            }
        }

        return $this->ver($id);
    }

    /** @param array<string, mixed> $datos */
    private function programarAviso(int $idCita, int $minutosAntes, array $datos): void
    {
        helper('vip2system');
        $cita = $this->ver($idCita);
        $inicio = new DateTimeImmutable((string) $cita['inicio_at']);
        $minutosAntes = max(0, $minutosAntes);
        $cuando = $minutosAntes > 0
            ? $inicio->modify('-' . $minutosAntes . ' minutes')
            : $inicio;
        $tz = new DateTimeZone(config('App')->appTimezone);
        $ahora = new DateTimeImmutable('now', $tz);
        // Si el aviso ya pasó o es inmediato, sale en el próximo ciclo del socket.
        if ($cuando->getTimestamp() < $ahora->getTimestamp()) {
            $cuando = $ahora;
        }

        $modo = (string) ($datos['aviso_modo'] ?? 'texto');
        if (! in_array($modo, ['texto', 'plantilla'], true)) {
            $modo = 'texto';
        }

        $mensaje = trim((string) ($datos['aviso_mensaje'] ?? ''));
        if ($modo === 'texto' && $mensaje === '') {
            $mensaje = 'Hola {{nombre}}, te recordamos tu cita "{{titulo_cita}}" el {{fecha_cita}} a las {{hora_cita}}.';
        }

        $contexto = [
            'fecha_cita' => $inicio->format('d/m/Y'),
            'hora_cita' => $inicio->format('H:i'),
            'titulo_cita' => (string) $cita['titulo'],
            'inicio_at' => $inicio->format('Y-m-d H:i:s'),
        ];

        $payload = [
            'nombre' => 'Aviso cita: ' . mb_substr((string) $cita['titulo'], 0, 90),
            'modo' => $modo,
            'mensaje' => $modo === 'texto' ? $mensaje : null,
            'plantilla' => $modo === 'plantilla' ? ($datos['aviso_plantilla'] ?? null) : null,
            'filtros' => ['id_cliente' => (int) $cita['id_cliente']],
            'programado_at' => $cuando->format('Y-m-d H:i:s'),
            'id_cita' => $idCita,
            'contexto' => $contexto,
            'inmediato' => true,
        ];

        $recordatorio = recordatorios()->crear($payload);
        (new CitaModel())->update($idCita, ['id_recordatorio' => (int) ($recordatorio['id'] ?? 0) ?: null]);
    }

    private function exigirCliente(int $idCliente): void
    {
        $fila = $this->db->table('cliente')
            ->select('id')
            ->where('id', $idCliente)
            ->where('id_empresa', $this->consulta->idEmpresa())
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if ($fila === null) {
            throw new DomainException('Ese cliente no pertenece a tu empresa.');
        }
    }

    private function clienteDeConversacion(int $idConversacion): int
    {
        $fila = $this->db->table('conversacion')
            ->select('id_cliente')
            ->where('id', $idConversacion)
            ->where('id_empresa', $this->consulta->idEmpresa())
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if ($fila === null) {
            throw new DomainException('No encontramos esa conversación.');
        }

        return (int) $fila['id_cliente'];
    }

    private function exigirConversacionDelCliente(int $idConversacion, int $idCliente): void
    {
        $ok = $this->db->table('conversacion')
            ->where('id', $idConversacion)
            ->where('id_cliente', $idCliente)
            ->where('id_empresa', $this->consulta->idEmpresa())
            ->where('deleted_at', null)
            ->countAllResults() > 0;
        if (! $ok) {
            throw new DomainException('La conversación no corresponde a ese cliente.');
        }
    }

    private function parsearInicio(string $raw, bool $permitirPasado = false): DateTimeImmutable
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new DomainException('Indica fecha y hora de la cita.');
        }
        try {
            $cuando = new DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw new DomainException('La fecha de la cita no es válida.');
        }
        $tz = new DateTimeZone(config('App')->appTimezone);
        $cuando = $cuando->setTimezone($tz);
        $ahora = new DateTimeImmutable('now', $tz);
        if (! $permitirPasado && $cuando->getTimestamp() < $ahora->getTimestamp() - 60) {
            throw new DomainException('La cita no puede estar en el pasado.');
        }
        if ($cuando->getTimestamp() > $ahora->getTimestamp() + self::MAX_DIAS * 86400) {
            throw new DomainException('El máximo es ' . self::MAX_DIAS . ' días.');
        }

        return $cuando;
    }

    private function parsearFin(mixed $raw, DateTimeImmutable $inicio): ?DateTimeImmutable
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        try {
            $fin = new DateTimeImmutable((string) $raw);
        } catch (\Throwable) {
            throw new DomainException('La hora de fin no es válida.');
        }
        $fin = $fin->setTimezone(new DateTimeZone(config('App')->appTimezone));
        if ($fin->getTimestamp() <= $inicio->getTimestamp()) {
            throw new DomainException('La hora de fin debe ser después del inicio.');
        }

        return $fin;
    }

    private function normalizarFecha(string $raw, bool $finDelDia): string
    {
        try {
            $fecha = new DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw new DomainException('Rango de fechas inválido.');
        }
        if ($finDelDia && ! str_contains($raw, 'T') && ! str_contains($raw, ' ')) {
            return $fecha->format('Y-m-d') . ' 23:59:59';
        }

        return $fecha->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $fila @return array<string, mixed> */
    private function presentar(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'id_cliente' => (int) $fila['id_cliente'],
            'id_conversacion' => $fila['id_conversacion'] !== null ? (int) $fila['id_conversacion'] : null,
            'titulo' => (string) $fila['titulo'],
            'notas' => $fila['notas'],
            'inicio_at' => $fila['inicio_at'],
            'fin_at' => $fila['fin_at'],
            'estado' => (string) $fila['estado'],
            'id_recordatorio' => $fila['id_recordatorio'] !== null ? (int) $fila['id_recordatorio'] : null,
            'cliente_nombre' => $fila['cliente_nombre'] ?? null,
            'cliente_telefono' => $fila['cliente_telefono'] ?? null,
            'creador' => $fila['creador'] ?? null,
            'creado' => $fila['created_at'] ?? null,
        ];
    }
}
