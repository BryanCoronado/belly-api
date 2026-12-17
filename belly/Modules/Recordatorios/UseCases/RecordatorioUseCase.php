<?php

namespace Belly\Recordatorios\UseCases;

use Belly\Crm\Services\ConsultaClientes;
use Belly\Crm\UseCases\AjustesCrmUseCase;
use Belly\Crm\UseCases\EnvioMasivoUseCase;
use Belly\Recordatorios\Models\RecordatorioModel;
use Belly\Services\Autorizacion;
use Belly\Services\ContextoEmpresa;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Recordatorios independientes del bot: se programan por segmento CRM
 * (etiquetas en combinación AND, etapa, tipo, ventana…) y al vencer
 * lanzan un envío masivo reutilizando el pipeline de WhatsApp.
 */
class RecordatorioUseCase
{
    private const MAX_DESTINATARIOS = 5000;
    private const MIN_MINUTOS = 1;
    private const MAX_DIAS = 365;
    private const RECURRENCIAS = ['una_vez', 'diario', 'semanal'];

    private BaseConnection $db;
    private ConsultaClientes $consulta;
    private AjustesCrmUseCase $ajustes;
    private EnvioMasivoUseCase $envios;

    public function __construct(
        ?ConsultaClientes $consulta = null,
        ?AjustesCrmUseCase $ajustes = null,
        ?EnvioMasivoUseCase $envios = null
    ) {
        $this->db = db_connect();
        $this->consulta = $consulta ?? new ConsultaClientes($this->db);
        $this->ajustes = $ajustes ?? new AjustesCrmUseCase($this->consulta);
        $this->envios = $envios ?? new EnvioMasivoUseCase($this->consulta, $this->ajustes);
    }

    /**
     * Conteos + muestra de clientes que recibirían el recordatorio.
     *
     * @return array<string, mixed>
     */
    public function audiencia(array $filtros, ?string $modo = null): array
    {
        return $this->envios->audiencia($filtros, $modo);
    }

    /** @return list<array<string, mixed>> */
    public function plantillas(int $idApp = 0): array
    {
        return $this->envios->plantillas($idApp);
    }

    /** @return list<array<string, mixed>> */
    public function listar(): array
    {
        $filas = (new RecordatorioModel())
            ->select('recordatorio.*, up.nombres AS creador')
            ->join('usuario_perfil up', 'up.id_usuario = recordatorio.id_usuario AND up.deleted_at IS NULL', 'left')
            ->orderBy('recordatorio.programado_at', 'DESC')
            ->limit(100)
            ->findAll();

        return array_map(fn (array $fila) => $this->presentar($fila), $filas);
    }

    /** @return array<string, mixed> */
    public function ver(int $id): array
    {
        $fila = (new RecordatorioModel())
            ->select('recordatorio.*, up.nombres AS creador')
            ->join('usuario_perfil up', 'up.id_usuario = recordatorio.id_usuario AND up.deleted_at IS NULL', 'left')
            ->find($id);
        if (! is_array($fila)) {
            throw new DomainException('No encontramos ese recordatorio.');
        }

        return $this->presentar($fila);
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function crear(array $datos): array
    {
        helper('vip2system');
        $usuario = Autorizacion::usuario();
        if ($usuario === null || (int) ($usuario->id ?? 0) <= 0) {
            throw new DomainException('Inicia sesión para programar el recordatorio.');
        }

        $nombre = trim((string) ($datos['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            throw new DomainException('Ponle un nombre (hasta 120 letras).');
        }

        $modo = (string) ($datos['modo'] ?? '');
        if (! in_array($modo, ['texto', 'plantilla'], true)) {
            throw new DomainException('Elige si mandas un texto o una plantilla.');
        }

        $mensaje = null;
        $plantilla = null;
        if ($modo === 'texto') {
            $mensaje = trim((string) ($datos['mensaje'] ?? ''));
            if ($mensaje === '' || mb_strlen($mensaje) > 4000) {
                throw new DomainException('Escribe el mensaje (hasta 4000 letras).');
            }
        } else {
            $plantilla = $this->plantillaValida($datos['plantilla'] ?? null);
        }

        $filtros = ConsultaClientes::filtrosDe((array) ($datos['filtros'] ?? []));
        $idCita = (int) ($datos['id_cita'] ?? 0) ?: null;
        $idApp = (int) ($datos['id_app'] ?? $filtros['id_app'] ?? 0);
        $idAppCita = $idApp === 0 ? $this->appDeCita($idCita) : 0;
        try {
            $app = $this->appDeEmpresa($idApp ?: $idAppCita);
        } catch (DomainException $e) {
            if ($idAppCita === 0) {
                throw $e;
            }
            $app = $this->appDeEmpresa();
        }
        $filtros['id_app'] = (int) $app['id'];
        $inmediato = ! empty($datos['inmediato']) || $idCita !== null;
        $cuando = $this->parsearCuando((string) ($datos['programado_at'] ?? ''), $inmediato);
        $contexto = $this->contextoDe($datos['contexto'] ?? null, $idCita);
        $this->exigirSegmento($filtros);

        $filtrosAudiencia = $modo === 'texto' ? ['ventana' => 'abierta'] + $filtros : $filtros;
        $total = $this->contarContactables($filtrosAudiencia);
        if ($total === 0) {
            throw new DomainException($modo === 'texto'
                ? 'Nadie de ese grupo te escribió en las últimas 24 horas. Usa una plantilla o cambia los filtros.'
                : 'No hay clientes con WhatsApp en ese grupo. Revisa etiquetas y filtros.');
        }
        if ($total > self::MAX_DESTINATARIOS) {
            throw new DomainException('Puedes programar hasta ' . self::MAX_DESTINATARIOS . ' clientes. Filtra un poco más.');
        }

        $recurrencia = (string) ($datos['recurrencia'] ?? 'una_vez');
        if (! in_array($recurrencia, self::RECURRENCIAS, true)) {
            throw new DomainException('La repetición no es válida.');
        }
        if ($idCita !== null) {
            $recurrencia = 'una_vez';
        }

        $id = (int) (new RecordatorioModel())->insert([
            'id_empresa' => $this->consulta->idEmpresa(),
            'id_app' => (int) $app['id'],
            'id_usuario' => (int) $usuario->id,
            'nombre' => $nombre,
            'modo' => $modo,
            'mensaje' => $mensaje,
            'plantilla' => $plantilla !== null ? json_encode($plantilla, JSON_UNESCAPED_UNICODE) : null,
            'filtros' => json_encode($filtros, JSON_UNESCAPED_UNICODE),
            'programado_at' => $cuando->format('Y-m-d H:i:s'),
            'recurrencia' => $recurrencia,
            'estado' => 'programado',
            'total' => $total,
            'id_cita' => $idCita,
            'contexto' => $contexto !== [] ? json_encode($contexto, JSON_UNESCAPED_UNICODE) : null,
        ]);

        return $this->ver($id);
    }

    /** @return array<string, mixed> */
    public function cancelar(int $id): array
    {
        $modelo = new RecordatorioModel();
        $fila = $modelo->find($id);
        if (! is_array($fila)) {
            throw new DomainException('No encontramos ese recordatorio.');
        }
        if ($fila['estado'] !== 'programado') {
            throw new DomainException('Solo se pueden cancelar recordatorios pendientes.');
        }

        $modelo->update($id, [
            'estado' => 'cancelado',
            'terminado_at' => date('Y-m-d H:i:s'),
            'detalle' => 'Cancelado por un usuario.',
        ]);

        return $this->ver($id);
    }

    /** Vuelve a poner en cola un recordatorio fallido (p. ej. error del socket). */
    public function reintentar(int $id): array
    {
        $modelo = new RecordatorioModel();
        $fila = $modelo->find($id);
        if (! is_array($fila)) {
            throw new DomainException('No encontramos ese recordatorio.');
        }
        if ($fila['estado'] !== 'fallido') {
            throw new DomainException('Solo se pueden reintentar recordatorios fallidos.');
        }

        $modelo->update($id, [
            'estado' => 'programado',
            'programado_at' => date('Y-m-d H:i:s'),
            'terminado_at' => null,
            'detalle' => null,
            'id_envio' => null,
        ]);

        return $this->ver($id);
    }

    /** Lo llama el socket: lanza los recordatorios cuya hora ya pasó. */
    public function procesarPendientes(int $limite = 20): int
    {
        $consulta = $this->db->table('recordatorio')
            ->select('id, id_empresa')
            ->where('estado', 'programado')
            ->where('deleted_at', null)
            ->where('programado_at <=', date('Y-m-d H:i:s'))
            ->orderBy('programado_at', 'ASC')
            ->limit($limite);
        // Cuenta suspendida: el recordatorio espera y sale cuando la empresa paga.
        $bloqueadas = \Belly\Configuracion\UseCases\SuscripcionUseCase::idsBloqueadas();
        if ($bloqueadas !== []) {
            $consulta->whereNotIn('id_empresa', $bloqueadas);
        }
        $filas = $consulta->get()->getResultArray();

        $hechos = 0;
        foreach ($filas as $fila) {
            if (! \Belly\Services\ModulosPlan::permite((int) $fila['id_empresa'], 'recordatorios')) {
                $this->db->table('recordatorio')->where('id', (int) $fila['id'])->where('estado', 'programado')->update([
                    'estado' => 'cancelado',
                    'detalle' => 'Tu plan no incluye los recordatorios.',
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                continue;
            }
            $ok = ContextoEmpresa::ejecutarComo(
                (int) $fila['id_empresa'],
                fn (): int => $this->lanzar((int) $fila['id'])
            );
            $hechos += $ok;
        }

        return $hechos;
    }

    private function lanzar(int $id): int
    {
        $modelo = new RecordatorioModel();
        $fila = $this->db->table('recordatorio')
            ->where('id', $id)
            ->where('estado', 'programado')
            ->where('deleted_at', null)
            ->get()->getRowArray();
        if (! is_array($fila)) {
            return 0;
        }

        // Reserva el turno para no lanzarlo dos veces.
        $this->db->table('recordatorio')
            ->where('id', $id)
            ->where('estado', 'programado')
            ->update(['estado' => 'enviando', 'updated_at' => date('Y-m-d H:i:s')]);
        if ($this->db->affectedRows() === 0) {
            return 0;
        }

        $filtros = json_decode((string) ($fila['filtros'] ?? '{}'), true);
        $plantilla = json_decode((string) ($fila['plantilla'] ?? 'null'), true);
        $contexto = json_decode((string) ($fila['contexto'] ?? '{}'), true);
        if (! is_array($contexto)) {
            $contexto = [];
        }
        $mensaje = $this->aplicarContexto((string) ($fila['mensaje'] ?? ''), $contexto);
        if (is_array($plantilla) && isset($plantilla['parametros']) && is_array($plantilla['parametros'])) {
            $plantilla['parametros'] = array_map(
                fn ($valor) => $this->aplicarContexto((string) $valor, $contexto),
                $plantilla['parametros']
            );
        }

        try {
            $envio = $this->envios->crearConUsuario([
                'nombre' => (string) $fila['nombre'],
                'modo' => (string) $fila['modo'],
                'mensaje' => $mensaje !== '' ? $mensaje : $fila['mensaje'],
                'plantilla' => is_array($plantilla) ? $plantilla : null,
                'filtros' => is_array($filtros) ? $filtros : [],
                'id_app' => (int) ($fila['id_app'] ?? 0),
            ], (int) $fila['id_usuario']);

            $idEnvio = (int) ($envio['id'] ?? 0) ?: null;
            $total = (int) ($envio['total'] ?? $fila['total']);
            $recurrencia = (string) ($fila['recurrencia'] ?? 'una_vez');
            if (in_array($recurrencia, ['diario', 'semanal'], true)) {
                $siguiente = $this->siguienteRecurrencia((string) $fila['programado_at'], $recurrencia);
                $modelo->update($id, [
                    'estado' => 'programado',
                    'programado_at' => $siguiente->format('Y-m-d H:i:s'),
                    'id_envio' => $idEnvio,
                    'total' => $total,
                    'terminado_at' => null,
                    'detalle' => 'Último envío #' . ($idEnvio ?? '—'),
                ]);
            } else {
                $modelo->update($id, [
                    'estado' => 'terminado',
                    'id_envio' => $idEnvio,
                    'total' => $total,
                    'terminado_at' => date('Y-m-d H:i:s'),
                    'detalle' => null,
                ]);
            }
        } catch (\Throwable $e) {
            log_message('error', '[RECORDATORIO] id=' . $id . ' ' . $e->getMessage());
            $modelo->update($id, [
                'estado' => 'fallido',
                'terminado_at' => date('Y-m-d H:i:s'),
                'detalle' => mb_substr($e->getMessage(), 0, 255),
            ]);
        }

        return 1;
    }

    private function siguienteRecurrencia(string $programadoAt, string $recurrencia): DateTimeImmutable
    {
        $tz = new DateTimeZone(config('App')->appTimezone);
        try {
            $base = new DateTimeImmutable($programadoAt, $tz);
        } catch (\Throwable) {
            $base = new DateTimeImmutable('now', $tz);
        }
        $paso = $recurrencia === 'semanal' ? '+1 week' : '+1 day';
        $siguiente = $base->modify($paso);
        $ahora = new DateTimeImmutable('now', $tz);
        while ($siguiente->getTimestamp() <= $ahora->getTimestamp()) {
            $siguiente = $siguiente->modify($paso);
        }

        return $siguiente;
    }

    /** @param array<string, mixed> $filtros */
    private function exigirSegmento(array $filtros): void
    {
        $etiquetas = $this->consulta->listaIds($filtros['id_etiqueta'] ?? null);
        $tieneCliente = $this->consulta->listaIds($filtros['id_cliente'] ?? null) !== [];
        $tieneEtapa = ($filtros['id_etapa'] ?? null) !== null && $filtros['id_etapa'] !== '';
        $tieneTipo = ($filtros['id_tipo'] ?? null) !== null && $filtros['id_tipo'] !== '';
        $tieneVentana = in_array((string) ($filtros['ventana'] ?? ''), ['abierta', 'cerrada'], true);
        $tieneAsesor = (int) ($filtros['id_asesor'] ?? 0) > 0;
        $tieneBusqueda = trim((string) ($filtros['q'] ?? '')) !== '';

        if ($etiquetas === [] && ! $tieneCliente && ! $tieneEtapa && ! $tieneTipo && ! $tieneVentana && ! $tieneAsesor && ! $tieneBusqueda) {
            throw new DomainException('Elige un cliente, una etiqueta, etapa u otro filtro. Así evitas mandar a toda la base sin querer.');
        }
    }

    /**
     * @param mixed $entrada
     * @return array<string, string>
     */
    private function contextoDe(mixed $entrada, ?int $idCita): array
    {
        $base = is_array($entrada) ? $entrada : [];
        if ($idCita !== null && $idCita > 0 && $base === []) {
            $cita = $this->db->table('cita')
                ->select('titulo, inicio_at')
                ->where('id', $idCita)
                ->where('id_empresa', $this->consulta->idEmpresa())
                ->where('deleted_at', null)
                ->get()->getRowArray();
            if (is_array($cita)) {
                try {
                    $inicio = new DateTimeImmutable((string) $cita['inicio_at']);
                    $base = [
                        'fecha_cita' => $inicio->format('d/m/Y'),
                        'hora_cita' => $inicio->format('H:i'),
                        'titulo_cita' => (string) $cita['titulo'],
                        'inicio_at' => $inicio->format('Y-m-d H:i:s'),
                    ];
                } catch (\Throwable) {
                    $base = ['titulo_cita' => (string) ($cita['titulo'] ?? '')];
                }
            }
        }

        $salida = [];
        foreach (['fecha_cita', 'hora_cita', 'titulo_cita', 'inicio_at'] as $clave) {
            if (! empty($base[$clave])) {
                $salida[$clave] = trim((string) $base[$clave]);
            }
        }

        return $salida;
    }

    /** @param array<string, string> $contexto */
    private function aplicarContexto(string $texto, array $contexto): string
    {
        if ($texto === '' || $contexto === []) {
            return $texto;
        }
        $resultado = $texto;
        foreach ($contexto as $clave => $valor) {
            $resultado = preg_replace('/\{\{\s*' . preg_quote($clave, '/') . '\s*\}\}/iu', $valor, $resultado) ?? $resultado;
        }

        return $resultado;
    }

    /** @param array<string, mixed> $filtros */
    private function contarContactables(array $filtros): int
    {
        return (int) ($this->envios->audiencia($filtros)['total'] ?? 0);
    }

    private function parsearCuando(string $raw, bool $inmediato = false): DateTimeImmutable
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new DomainException('Indica la fecha y hora del recordatorio.');
        }

        try {
            $cuando = new DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw new DomainException('La fecha del recordatorio no es válida.');
        }

        $tz = new DateTimeZone(config('App')->appTimezone);
        $cuando = $cuando->setTimezone($tz);
        $ahora = new DateTimeImmutable('now', $tz);

        if ($inmediato) {
            if ($cuando->getTimestamp() < $ahora->getTimestamp()) {
                $cuando = $ahora;
            }
        } elseif ($cuando->getTimestamp() < $ahora->getTimestamp() + self::MIN_MINUTOS * 60) {
            throw new DomainException('Programa al menos ' . self::MIN_MINUTOS . ' minutos en el futuro.');
        }
        if ($cuando->getTimestamp() > $ahora->getTimestamp() + self::MAX_DIAS * 86400) {
            throw new DomainException('El máximo es ' . self::MAX_DIAS . ' días.');
        }

        return $cuando;
    }

    /** @return array<string, mixed> */
    private function plantillaValida(mixed $entrada): array
    {
        if (! is_array($entrada)) {
            throw new DomainException('Elige una plantilla aprobada.');
        }
        $id = trim((string) ($entrada['id'] ?? ''));
        $name = trim((string) ($entrada['name'] ?? ''));
        if ($id === '' || $name === '') {
            throw new DomainException('Elige una plantilla aprobada.');
        }
        $parametros = array_values(array_map(
            static fn ($v) => trim((string) $v),
            is_array($entrada['parametros'] ?? null) ? $entrada['parametros'] : []
        ));
        foreach ($parametros as $valor) {
            if ($valor === '') {
                throw new DomainException('Completa todas las variables de la plantilla.');
            }
        }

        return [
            'id' => $id,
            'name' => $name,
            'language' => (string) ($entrada['language'] ?? 'es'),
            'parametros' => $parametros,
            'vista' => (string) ($entrada['vista'] ?? ''),
        ];
    }

    /** @return array{id:int} */
    private function appDeEmpresa(int $idApp = 0): array
    {
        return $this->consulta->appWhatsapp('Conecta tu número de WhatsApp antes de programar recordatorios.', $idApp);
    }

    /** El aviso de una cita sale por el número del chat donde se agendó. */
    private function appDeCita(?int $idCita): int
    {
        if ($idCita === null || ! db_connect()->tableExists('cita')) {
            return 0;
        }
        $fila = db_connect()->table('cita')
            ->select('conversacion.id_app')
            ->join('conversacion', 'conversacion.id = cita.id_conversacion', 'left')
            ->where('cita.id', $idCita)
            ->get()->getRowArray();

        return (int) ($fila['id_app'] ?? 0);
    }

    /** @param array<string, mixed> $fila @return array<string, mixed> */
    private function presentar(array $fila): array
    {
        $filtros = json_decode((string) ($fila['filtros'] ?? '{}'), true);
        $plantilla = json_decode((string) ($fila['plantilla'] ?? 'null'), true);

        $contexto = json_decode((string) ($fila['contexto'] ?? 'null'), true);

        return [
            'id' => (int) $fila['id'],
            'nombre' => (string) $fila['nombre'],
            'modo' => (string) $fila['modo'],
            'mensaje' => $fila['mensaje'],
            'plantilla' => is_array($plantilla) ? $plantilla : null,
            'filtros' => is_array($filtros) ? $filtros : [],
            'programado_at' => $fila['programado_at'],
            'recurrencia' => (string) ($fila['recurrencia'] ?? 'una_vez'),
            'estado' => (string) $fila['estado'],
            'total' => (int) $fila['total'],
            'id_envio' => $fila['id_envio'] !== null ? (int) $fila['id_envio'] : null,
            'id_cita' => isset($fila['id_cita']) && $fila['id_cita'] !== null ? (int) $fila['id_cita'] : null,
            'contexto' => is_array($contexto) ? $contexto : null,
            'detalle' => $fila['detalle'],
            'creador' => $fila['creador'] ?? null,
            'creado' => $fila['created_at'] ?? null,
            'terminado' => $fila['terminado_at'] ?? null,
        ];
    }
}
