<?php

namespace Belly\AgenteIa\UseCases;

use Belly\AgenteIa\Domain\ContextoAtencion;
use Belly\AgenteIa\Domain\Indicaciones;
use Belly\AgenteIa\Domain\ModeloLenguaje;
use Belly\AgenteIa\Services\AgenteRepositorio;
use Belly\AgenteIa\Services\ClienteOpenAI;
use Belly\AgenteIa\Services\RespondedorIa;
use Belly\Flujos\UseCases\RegistroFlujoUseCase;
use Belly\Services\ModulosPlan;
use DomainException;

/**
 * El asistente de IA atendiendo chats de WhatsApp. Contesta hasta que el cliente pide una persona,
 * se llega al máximo de respuestas, la IA decide pedir ayuda o algo falla; entonces el chat sigue
 * por la salida «Pasar a una persona» del reparto.
 * Todo se llama desde el webhook, por eso recibe la empresa de forma explícita.
 */
class AtencionIaUseCase
{
    /** Evita que dos asistentes se pasen el chat entre ellos sin fin. */
    private const MAX_CADENA = 3;

    /** Pases flujo ↔ asistente dentro del mismo mensaje; corta un ciclo flujo → IA → flujo → IA. */
    private static int $pasesFlujo = 0;

    private AgenteRepositorio $repositorio;
    private ModeloLenguaje $modelo;

    public function __construct(?AgenteRepositorio $repositorio = null, ?ModeloLenguaje $modelo = null)
    {
        $this->repositorio = $repositorio ?? new AgenteRepositorio();
        $this->modelo = $modelo ?? new ClienteOpenAI();
    }

    /** Usuario con el que figura el asistente como dueño del chat. */
    public function usuarioAsistente(int $idEmpresa): int
    {
        return $this->repositorio->usuarioAsistente($idEmpresa);
    }

    public function atendiendo(int $idConversacion): bool
    {
        return $this->repositorio->sesionActiva($idConversacion) !== null;
    }

    /** El reparto eligió a un asistente: empieza a atender y contesta el mensaje que acaba de llegar. */
    public function iniciar(int $idEmpresa, int $idConversacion, int $idAgente, ?string $nodo, string $texto, int $cadena = 0): void
    {
        $this->repositorio->terminarSesiones($idConversacion, 'terminada');
        $this->repositorio->crearSesion($idEmpresa, $idConversacion, $idAgente, $nodo);
        $this->alRecibirMensaje($idEmpresa, $idConversacion, $texto, $cadena);
    }

    /** @return bool true si el asistente se hizo cargo del mensaje (el bot de flujos no debe contestar) */
    public function alRecibirMensaje(int $idEmpresa, int $idConversacion, string $texto, int $cadena = 0): bool
    {
        $sesion = $this->repositorio->sesionActiva($idConversacion);
        if ($sesion === null) {
            return false;
        }

        if (! ModulosPlan::permite($idEmpresa, 'ia')) {
            $this->traspasar($idEmpresa, $sesion, null, 'Tu plan no incluye el asistente IA', $texto, $cadena);

            return true;
        }

        $agente = $this->repositorio->agente($idEmpresa, (int) $sesion['id_agente']);
        if ($agente === null || ! $agente['activo'] || $this->repositorio->conexionDeAgente($idEmpresa, $agente) === null) {
            $this->traspasar($idEmpresa, $sesion, null, 'El asistente está apagado o sin conexión con OpenAI', $texto, $cadena);

            return true;
        }

        if (Indicaciones::pideTraspaso($texto, $agente['palabras_traspaso'])) {
            $this->traspasar($idEmpresa, $sesion, $agente, 'El cliente pidió hablar con una persona', $texto, $cadena);

            return true;
        }

        $tope = (int) $agente['max_respuestas'];
        if (empresa()->modoAhorro($idEmpresa)) {
            $tope = min($tope, 2);
        }
        if ((int) $sesion['respuestas'] >= $tope) {
            $this->traspasar($idEmpresa, $sesion, $agente, 'El asistente llegó a su máximo de respuestas', $texto, $cadena);

            return true;
        }

        if (service('CostosWhatsappUseCase')->automaticoDebeCallar($idEmpresa)) {
            $this->traspasar($idEmpresa, $sesion, null, 'Modo ahorro: se acabó el cupo de WhatsApp', $texto, $cadena);

            return true;
        }

        try {
            $respuesta = (new RespondedorIa($this->repositorio, $this->modelo))->responder(
                $idEmpresa,
                $agente,
                $this->charla($idConversacion),
                $this->repositorio->nombreCliente($idConversacion),
                ContextoAtencion::limpiar($sesion['contexto'] ?? null),
                $idConversacion,
                fn (string $url, string $pie): bool => $this->enviarFoto($idConversacion, $url, $pie)
            );
        } catch (\Throwable $e) {
            log_message('error', '[IA] conv=' . $idConversacion . ': ' . $e->getMessage());
            $this->traspasar($idEmpresa, $sesion, $agente, 'El asistente no pudo responder: ' . mb_substr($e->getMessage(), 0, 120), $texto, $cadena);

            return true;
        }

        $contexto = ContextoAtencion::anotarDesdeTexto($respuesta['contexto'], (string) ($respuesta['texto'] ?? ''));
        $enviado = $respuesta['texto'] !== null && $this->enviar($idConversacion, $respuesta['texto']);
        $this->repositorio->actualizarSesion((int) $sesion['id'], [
            'respuestas' => (int) $sesion['respuestas'] + ($enviado ? 1 : 0),
            'contexto' => json_encode($contexto, JSON_UNESCAPED_UNICODE),
        ]);
        $this->archivarDatosAsistente($idEmpresa, $idConversacion, $agente, $contexto);

        if ($respuesta['traspaso'] !== null) {
            $this->traspasar($idEmpresa, $sesion, $enviado ? null : $agente, $respuesta['traspaso'], $texto, $cadena);
        }

        return true;
    }

    /** Lo que el asistente fue anotando entra al mismo historial que los flujos. Si falla, el chat sigue. */
    private function archivarDatosAsistente(int $idEmpresa, int $idConversacion, array $agente, array $contexto): void
    {
        try {
            $campos = is_array($agente['herramientas']['campos'] ?? null) ? $agente['herramientas']['campos'] : [];
            (new RegistroFlujoUseCase())->archivarAsistente($idEmpresa, $idConversacion, (string) ($agente['nombre'] ?? 'Asistente'), $contexto, $campos);
        } catch (\Throwable $e) {
            log_message('error', '[IA] Registro conv=' . $idConversacion . ': ' . $e->getMessage());
        }
    }

    /** Una persona escribió en el chat: el asistente deja de contestar. */
    public function pausarPorAsesor(int $idConversacion): void
    {
        if ($idConversacion > 0) {
            $this->repositorio->terminarSesiones($idConversacion, 'pausada', 'Una persona tomó el chat');
        }
    }

    /** Estado del asistente en un chat (detalle y sockets). @return array<string, mixed> */
    public function metaConversacion(int $idEmpresa, int $idConversacion, ?int $usuarioEsBot = null): array
    {
        $sesion = $this->repositorio->sesionActiva($idConversacion);
        $agenteNombre = null;
        $agenteColor = null;
        $idAgente = null;
        if ($sesion !== null) {
            $idAgente = (int) ($sesion['id_agente'] ?? 0);
            $agente = $idAgente > 0 ? $this->repositorio->agente($idEmpresa, $idAgente) : null;
            $agenteNombre = $agente !== null ? (string) $agente['nombre'] : null;
            $agenteColor = $agente !== null ? (string) ($agente['color'] ?? '#c026d3') : null;
        }

        $iaActiva = $sesion !== null;

        return [
            'ia_activa' => $iaActiva,
            'id_agente' => $idAgente,
            'agente_nombre' => $agenteNombre,
            'agente_color' => $agenteColor,
            'es_conversacion_ia' => $iaActiva || (int) ($usuarioEsBot ?? 0) === 1,
            'estado' => $sesion['estado'] ?? null,
            'motivo' => $iaActiva ? 'activa' : 'sin_ia',
        ];
    }

    /**
     * Pasa un chat ya abierto al asistente: responde el pendiente del cliente si lo hay.
     *
     * @return array<string, mixed>
     */
    public function delegarDesdeAsesor(int $idEmpresa, int $idConversacion, ?int $idAgente, int $idUsuarioOrigen): array
    {
        if (! ModulosPlan::permite($idEmpresa, 'ia')) {
            throw new DomainException('Tu plan no incluye el asistente IA.');
        }

        $conversacion = conversaciones()->getConversacionProvider()->find($idConversacion);
        if ($conversacion === null) {
            throw new DomainException('No encontramos esa conversación.');
        }
        if ((int) ($conversacion->id_empresa ?? 0) !== $idEmpresa) {
            throw new DomainException('Esa conversación no es de tu empresa.');
        }
        if ((int) ($conversacion->id_estado ?? 0) === 2) {
            throw new DomainException('La conversación ya está finalizada.');
        }

        $agente = $this->resolverAgente($idEmpresa, $idAgente);
        if ($this->repositorio->conexionDeAgente($idEmpresa, $agente) === null) {
            throw new DomainException('Conecta tu cuenta de OpenAI en Asistente IA.');
        }

        bot_flujos()->pausarPorAsesor($idConversacion);
        $this->tomarChat($idEmpresa, $idConversacion, $agente);

        if ($this->ultimoMensajeEsDelCliente($idConversacion)) {
            $texto = $this->ultimoTextoCliente($idConversacion);
            if ($texto !== '') {
                $this->alRecibirMensaje($idEmpresa, $idConversacion, $texto);
            }
        }

        return $this->metaConversacion($idEmpresa, $idConversacion, 1);
    }

    /**
     * Un flujo terminó en «Pasar a la IA». Si el asistente elegido está apagado, atiende el primero encendido.
     * Contesta enseguida lo último que escribió el cliente; ve en el historial lo que preguntó el flujo.
     */
    public function delegarDesdeFlujo(int $idEmpresa, int $idConversacion, ?int $idAgente): void
    {
        if (! ModulosPlan::permite($idEmpresa, 'ia')) {
            throw new DomainException('Tu plan no incluye el asistente IA.');
        }
        if (self::$pasesFlujo >= self::MAX_CADENA) {
            throw new DomainException('El chat ya pasó varias veces entre el flujo y la IA en este mensaje.');
        }

        $agente = null;
        if ($idAgente !== null && $idAgente > 0) {
            $elegido = $this->repositorio->agente($idEmpresa, $idAgente);
            $agente = $elegido !== null && $elegido['activo'] ? $elegido : null;
        }
        $agente ??= $this->resolverAgente($idEmpresa, null);
        if ($this->repositorio->conexionDeAgente($idEmpresa, $agente) === null) {
            throw new DomainException('El asistente no tiene conexión con OpenAI.');
        }

        self::$pasesFlujo++;
        try {
            $this->tomarChat($idEmpresa, $idConversacion, $agente);
            $texto = $this->ultimoTextoCliente($idConversacion);
            if ($texto !== '') {
                $this->alRecibirMensaje($idEmpresa, $idConversacion, $texto);
            }
        } finally {
            self::$pasesFlujo--;
        }
    }

    /** El asistente queda como dueño del chat; id_asignado_por guarda a quién devolverlo. */
    private function tomarChat(int $idEmpresa, int $idConversacion, array $agente): void
    {
        $conversacion = conversaciones()->getConversacionProvider()->find($idConversacion);
        $idBot = $this->usuarioAsistente($idEmpresa);
        if ($conversacion !== null && (int) ($conversacion->id_usuario ?? 0) !== $idBot) {
            conversaciones()->transferirConversacion($idConversacion, $idBot, null);
        }

        $this->repositorio->terminarSesiones($idConversacion, 'terminada');
        $this->repositorio->crearSesion($idEmpresa, $idConversacion, (int) $agente['id'], null);
    }

    /** La persona retoma el chat: la IA deja de contestar. @return array<string, mixed> */
    public function retirarPorAsesor(int $idEmpresa, int $idConversacion, int $idUsuario): array
    {
        $conversacion = conversaciones()->getConversacionProvider()->find($idConversacion);
        if ($conversacion === null) {
            throw new DomainException('No encontramos esa conversación.');
        }
        if ((int) ($conversacion->id_empresa ?? 0) !== $idEmpresa) {
            throw new DomainException('Esa conversación no es de tu empresa.');
        }

        $this->repositorio->terminarSesiones($idConversacion, 'pausada', 'Una persona tomó el chat');

        if ((int) ($conversacion->id_usuario ?? 0) !== $idUsuario) {
            conversaciones()->transferirConversacion($idConversacion, $idUsuario, null);
        }

        return $this->metaConversacion($idEmpresa, $idConversacion, 0);
    }

    // ───────────── internos ─────────────

    /** @return array<string, mixed> */
    private function resolverAgente(int $idEmpresa, ?int $idAgente): array
    {
        if ($idAgente !== null && $idAgente > 0) {
            $agente = $this->repositorio->agente($idEmpresa, $idAgente);
            if ($agente === null) {
                throw new DomainException('No encontramos ese asistente.');
            }
            if (! $agente['activo']) {
                throw new DomainException('Ese asistente está apagado.');
            }

            return $agente;
        }

        foreach ($this->repositorio->agentes($idEmpresa) as $agente) {
            if ($agente['activo']) {
                return $agente;
            }
        }

        throw new DomainException('No hay ningún asistente encendido.');
    }

    private function ultimoMensajeEsDelCliente(int $idConversacion): bool
    {
        $fila = db_connect()->table('mensaje')
            ->select('contesta')
            ->where('id_conversacion', $idConversacion)->where('deleted_at', null)
            ->orderBy('id', 'DESC')->get(1)->getRowArray();

        return ($fila['contesta'] ?? '') === 'cliente';
    }

    private function ultimoTextoCliente(int $idConversacion): string
    {
        $fila = db_connect()->table('mensaje')
            ->select('mensaje')
            ->where('id_conversacion', $idConversacion)->where('deleted_at', null)->where('contesta', 'cliente')
            ->orderBy('id', 'DESC')->get(1)->getRowArray();

        return trim((string) ($fila['mensaje'] ?? ''));
    }

    /**
     * Avisa al cliente (si el agente tiene mensaje de traspaso) y sigue el reparto por la salida «humano».
     *
     * @param array<string, mixed> $sesion
     * @param array<string, mixed>|null $agente null = no enviar aviso al cliente
     */
    private function traspasar(int $idEmpresa, array $sesion, ?array $agente, string $motivo, string $texto, int $cadena): void
    {
        $idConversacion = (int) $sesion['id_conversacion'];
        if ($agente !== null && $agente['mensaje_traspaso'] !== '') {
            $this->enviar($idConversacion, $agente['mensaje_traspaso']);
        }
        $this->repositorio->terminarSesiones($idConversacion, 'derivada', mb_substr($motivo, 0, 200));

        $conversacion = conversaciones()->getConversacionProvider()->find($idConversacion);
        if ($conversacion === null) {
            return;
        }

        // Lo pasó una persona o un flujo (no el reparto): vuelve con quien lo tenía antes.
        if ($sesion['nodo_reparto'] === null) {
            $previo = (int) ($conversacion->id_asignado_por ?? 0);
            $this->entregar($idConversacion, $this->personaActiva($idEmpresa, $previo) ? $previo : asignador_chats()->respaldo($idEmpresa));

            return;
        }

        $asesorPrevio = conversaciones()->obtenerUltimoAsesorHumanoCliente((int) $conversacion->id_cliente, (int) $conversacion->id_app, $idConversacion);
        $decision = asignador_chats()->decidir($idEmpresa, [
            'recurrente' => $asesorPrevio !== null,
            'asesor_previo' => $asesorPrevio,
            'anuncio' => ($conversacion->registro ?? null) === 'anuncio_meta',
            'texto' => $texto,
            'id_app' => (int) $conversacion->id_app,
        ], (string) $sesion['nodo_reparto'], 'humano');

        if ($decision['tipo'] === 'agente' && $decision['id_agente'] !== (int) $sesion['id_agente'] && $cadena < self::MAX_CADENA) {
            $this->iniciar($idEmpresa, $idConversacion, (int) $decision['id_agente'], $decision['nodo'], $texto, $cadena + 1);

            return;
        }

        if ($decision['tipo'] === 'flujo' && self::$pasesFlujo < self::MAX_CADENA) {
            $this->entregar($idConversacion, $decision['id_usuario'] ?? asignador_chats()->respaldo($idEmpresa));
            self::$pasesFlujo++;
            try {
                bot_flujos()->alRecibirMensaje($idConversacion, $texto, '', false, true, $decision['id_flujo'] ?? null);
            } finally {
                self::$pasesFlujo--;
            }

            return;
        }

        $this->entregar($idConversacion, in_array($decision['tipo'], ['asesor', 'flujo'], true) ? $decision['id_usuario'] : asignador_chats()->respaldo($idEmpresa));
    }

    private function personaActiva(int $idEmpresa, int $idUsuario): bool
    {
        if ($idUsuario <= 0) {
            return false;
        }

        return db_connect()->table('usuario')
            ->where('id', $idUsuario)->where('id_empresa', $idEmpresa)
            ->where('activo', 1)->where('es_bot', 0)->where('deleted_at', null)
            ->countAllResults() > 0;
    }

    private function entregar(int $idConversacion, ?int $destino): void
    {
        if ($destino === null) {
            log_message('warning', '[IA] conv=' . $idConversacion . ' sin persona disponible para recibir el chat; queda con el asistente.');

            return;
        }
        $conversacion = conversaciones()->getConversacionProvider()->find($idConversacion);
        if ($conversacion !== null && (int) ($conversacion->id_usuario ?? 0) === $destino) {
            return;
        }

        try {
            conversaciones()->transferirConversacion($idConversacion, $destino, null, null);
        } catch (\Throwable $e) {
            log_message('error', '[IA] No se pudo pasar la conversación ' . $idConversacion . ' a ' . $destino . ': ' . $e->getMessage());
        }
    }

    /** @return list<array{rol: string, texto: string, foto?: array{id: string, ruta: string}}> */
    private function charla(int $idConversacion): array
    {
        $lineas = [];
        foreach ($this->repositorio->historial($idConversacion, Indicaciones::MAX_HISTORIAL) as $m) {
            $texto = trim((string) $m['mensaje']);
            $tipo = (string) ($m['media_type'] ?? 'text');
            $rol = $m['contesta'] === 'cliente' ? 'cliente' : 'asistente';
            if ($tipo === 'image' && $rol === 'cliente' && trim((string) ($m['media_path'] ?? '')) !== '') {
                $lineas[] = ['rol' => $rol, 'texto' => $texto, 'foto' => ['id' => (string) $m['id'], 'ruta' => (string) $m['media_path']]];
                continue;
            }
            if ($tipo !== 'text' && $tipo !== '') {
                $texto = trim('[Envió ' . $this->nombreAdjunto($tipo) . '] ' . $texto);
            }
            if ($texto !== '') {
                $lineas[] = ['rol' => $rol, 'texto' => $texto];
            }
        }

        return $lineas;
    }

    private function enviarFoto(int $idConversacion, string $url, string $pie): bool
    {
        $resultado = mensaje()->crearMensajeYEnviarWhatsapp([
            'id_conversacion' => $idConversacion,
            'contesta' => 'bot',
            'media_type' => 'image',
            'media_url' => $url,
            'mensaje' => $pie,
        ]);
        if (! ($resultado['success'] ?? false)) {
            log_message('error', '[IA] No se pudo enviar la foto conv=' . $idConversacion . ': ' . ($resultado['error'] ?? 'sin detalle'));

            return false;
        }

        return true;
    }

    private function nombreAdjunto(string $tipo): string
    {
        return match ($tipo) {
            'image' => 'una imagen',
            'audio' => 'un audio',
            'video' => 'un video',
            'document' => 'un documento',
            'location' => 'una ubicación',
            'sticker' => 'un sticker',
            default => 'un adjunto',
        };
    }

    private function enviar(int $idConversacion, string $texto): bool
    {
        $resultado = mensaje()->crearMensajeYEnviarWhatsapp([
            'id_conversacion' => $idConversacion,
            'contesta' => 'bot',
            'media_type' => 'text',
            'mensaje' => $texto,
        ]);
        if (! ($resultado['success'] ?? false)) {
            log_message('error', '[IA] No se pudo enviar la respuesta conv=' . $idConversacion . ': ' . ($resultado['error'] ?? 'sin detalle'));

            return false;
        }

        return true;
    }
}
