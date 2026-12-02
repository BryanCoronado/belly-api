<?php

namespace Belly\Flujos\Services;

use Belly\Flujos\Domain\EnviadorMensajes;

/** Entrega los mensajes del bot por el mismo camino que usa el chat (queda guardado como "automático"). */
class EnviadorWhatsapp implements EnviadorMensajes
{
    private const SEGUNDOS_VENTANA = 86400;

    public function enviar(int $idConversacion, array $mensaje): bool
    {
        if (($mensaje['tipo'] ?? '') === 'recordatorio') {
            return $this->enviarRecordatorio($idConversacion, $mensaje);
        }

        $datos = $this->aDatosDeEnvio($idConversacion, $mensaje);
        if ($datos === null) {
            return true;
        }

        $resultado = mensaje()->crearMensajeYEnviarWhatsapp($datos);
        if (! ($resultado['success'] ?? false)) {
            log_message('error', '[BOT] No se pudo enviar mensaje automático conv=' . $idConversacion . ': ' . ($resultado['error'] ?? 'sin detalle'));

            return false;
        }

        return true;
    }

    /**
     * Dentro de 24 h: texto/foto/video libre. Fuera: plantilla de Meta si está configurada.
     *
     * @param array{mensajes?:list<array>, plantilla?:?array} $mensaje
     */
    private function enviarRecordatorio(int $idConversacion, array $mensaje): bool
    {
        $libre = is_array($mensaje['mensajes'] ?? null) ? $mensaje['mensajes'] : [];
        $plantilla = is_array($mensaje['plantilla'] ?? null) ? $mensaje['plantilla'] : null;

        if ($this->ventanaAbierta($idConversacion)) {
            if ($libre === []) {
                log_message('warning', '[BOT] Recordatorio sin contenido libre y ventana abierta conv=' . $idConversacion);

                return true;
            }
            foreach ($libre as $parte) {
                if (! is_array($parte)) {
                    continue;
                }
                if (! $this->enviar($idConversacion, $parte)) {
                    return false;
                }
            }

            return true;
        }

        if ($plantilla === null) {
            log_message(
                'warning',
                '[BOT] Ventana de 24 h cerrada y sin plantilla Meta; se omite el recordatorio conv=' . $idConversacion
            );

            return true;
        }

        $params = [];
        foreach ((array) ($plantilla['parameters'] ?? []) as $texto) {
            $params[] = ['type' => 'text', 'text' => (string) $texto];
        }

        $resultado = mensaje()->enviarPlantillaWhatsapp([
            'id_conversacion' => $idConversacion,
            'template_id' => (string) ($plantilla['template_id'] ?? ''),
            'template_name' => (string) ($plantilla['template_name'] ?? ''),
            'language' => (string) ($plantilla['language'] ?? 'es'),
            'parameters' => $params,
            'contesta' => 'bot',
        ]);

        if (! ($resultado['success'] ?? false)) {
            log_message(
                'error',
                '[BOT] No se pudo enviar plantilla de recordatorio conv=' . $idConversacion . ': ' . ($resultado['error'] ?? 'sin detalle')
            );

            return false;
        }

        return true;
    }

    private function ventanaAbierta(int $idConversacion): bool
    {
        $fila = db_connect()->table('mensaje')
            ->selectMax('created_at', 'ultimo')
            ->where('id_conversacion', $idConversacion)
            ->where('contesta', 'cliente')
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();

        $ultimo = $fila['ultimo'] ?? null;
        if (! is_string($ultimo) || $ultimo === '') {
            return false;
        }

        $ts = strtotime($ultimo);

        return $ts !== false && (time() - $ts) < self::SEGUNDOS_VENTANA;
    }

    /** @return array<string, mixed>|null */
    private function aDatosDeEnvio(int $idConversacion, array $m): ?array
    {
        $base = ['id_conversacion' => $idConversacion, 'contesta' => 'bot'];

        return match ($m['tipo'] ?? '') {
            'texto' => ($m['texto'] ?? '') === '' ? null : $base + ['media_type' => 'text', 'mensaje' => $m['texto']],
            'imagen' => $base + ['media_type' => 'image', 'media_url' => $m['url'], 'mensaje' => $m['texto'] ?? ''],
            'video' => $base + ['media_type' => 'video', 'media_url' => $m['url'], 'mensaje' => $m['texto'] ?? ''],
            'audio' => $base + ['media_type' => 'audio', 'media_url' => $m['url']],
            'ubicacion' => $base + [
                'media_type' => 'location',
                'latitude' => (string) $m['latitud'],
                'longitude' => (string) $m['longitud'],
                'name' => $m['nombre'] ?? '',
                'address' => $m['direccion'] ?? '',
            ],
            'documento' => $base + ['media_type' => 'document', 'media_url' => $m['url'], 'filename' => $m['nombre'] ?? 'documento'],
            'botones' => $base + ['media_type' => 'text', 'mensaje' => $m['texto'], 'interactivo' => [
                'tipo' => 'botones', 'texto' => $m['texto'], 'botones' => $m['botones'],
            ]],
            'lista' => $base + ['media_type' => 'text', 'mensaje' => $m['texto'], 'interactivo' => [
                'tipo' => 'lista', 'texto' => $m['texto'], 'boton' => $m['boton'], 'opciones' => $m['opciones'],
            ]],
            default => null,
        };
    }
}
