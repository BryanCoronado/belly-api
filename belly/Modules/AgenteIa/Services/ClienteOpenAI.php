<?php

namespace Belly\AgenteIa\Services;

use Belly\AgenteIa\Domain\ModeloLenguaje;
use DomainException;

/** Habla con la API de OpenAI (chat completions) y traduce sus errores a mensajes entendibles. */
class ClienteOpenAI implements ModeloLenguaje
{
    private const URL = 'https://api.openai.com/v1';
    /** WhatsApp (Meta) reintenta el aviso si tardamos mucho en contestarle; mejor pasar a una persona que esperar. */
    private const SEGUNDOS = 20;
    private const MAX_TOKENS = 600;

    public function conversar(string $apiKey, string $modelo, array $mensajes, float $temperatura, array $herramientas): array
    {
        $cuerpo = [
            'model' => $modelo,
            'messages' => $mensajes,
            'temperature' => $temperatura,
            'max_tokens' => self::MAX_TOKENS,
        ];
        if ($herramientas !== []) {
            $cuerpo['tools'] = $herramientas;
            $cuerpo['tool_choice'] = 'auto';
        }
        $respuesta = $this->pedir('POST', '/chat/completions', $apiKey, $cuerpo);

        $mensaje = (array) ($respuesta['choices'][0]['message'] ?? []);
        $llamadas = [];
        foreach ((array) ($mensaje['tool_calls'] ?? []) as $llamada) {
            $argumentos = json_decode((string) ($llamada['function']['arguments'] ?? '{}'), true);
            $llamadas[] = [
                'id' => (string) ($llamada['id'] ?? ''),
                'nombre' => (string) ($llamada['function']['name'] ?? ''),
                'argumentos' => is_array($argumentos) ? $argumentos : [],
            ];
        }
        $texto = trim((string) ($mensaje['content'] ?? ''));

        return [
            'texto' => $texto !== '' ? $texto : null,
            'llamadas' => $llamadas,
            'mensaje' => array_intersect_key($mensaje, array_flip(['role', 'content', 'tool_calls'])) + ['role' => 'assistant'],
        ];
    }

    public function leerImagen(string $apiKey, string $modelo, string $imagenDataUrl, array $campos): array
    {
        $lista = [];
        foreach ($campos as $clave => $descripcion) {
            $lista[] = "- {$clave}: {$descripcion}";
        }
        $respuesta = $this->pedir('POST', '/chat/completions', $apiKey, [
            'model' => $modelo,
            'temperature' => 0,
            'max_tokens' => 300,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                [
                    'role' => 'system',
                    'content' => "Lees fotos que envían clientes (documentos, tarjetas de propiedad, etiquetas). Devuelve SOLO un JSON con estas claves:\n"
                        . implode("\n", $lista)
                        . "\nCopia cada dato exactamente como se ve. Si un dato no aparece, está cortado, borroso o tienes la menor duda, pon null. Nunca adivines ni completes caracteres.",
                ],
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => 'Lee los datos de esta foto.'],
                        ['type' => 'image_url', 'image_url' => ['url' => $imagenDataUrl, 'detail' => 'high']],
                    ],
                ],
            ],
        ]);

        $datos = json_decode((string) ($respuesta['choices'][0]['message']['content'] ?? ''), true);
        $lectura = [];
        foreach (array_keys($campos) as $clave) {
            $valor = is_array($datos) && is_scalar($datos[$clave] ?? null) ? trim((string) $datos[$clave]) : '';
            $lectura[$clave] = $valor !== '' && strtolower($valor) !== 'null' ? $valor : null;
        }

        return $lectura;
    }

    public function verificar(string $apiKey): void
    {
        $this->pedir('GET', '/models', $apiKey);
    }

    /** @return array<string, mixed> */
    private function pedir(string $metodo, string $ruta, string $apiKey, ?array $cuerpo = null): array
    {
        $opciones = [
            'headers' => ['Authorization' => 'Bearer ' . $apiKey, 'Content-Type' => 'application/json'],
            'http_errors' => false,
            'timeout' => self::SEGUNDOS,
            'connect_timeout' => 10,
        ];
        if ($cuerpo !== null) {
            $opciones['body'] = json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
        }

        try {
            $http = \Config\Services::curlrequest([], null, null, false)->request($metodo, self::URL . $ruta, $opciones);
        } catch (\Throwable $e) {
            log_message('error', '[IA] Sin conexión con OpenAI: ' . $e->getMessage());
            throw new DomainException('No pudimos conectarnos con OpenAI. Revisa la conexión a internet del servidor.');
        }

        $estado = $http->getStatusCode();
        $datos = json_decode((string) $http->getBody(), true);
        if ($estado >= 200 && $estado < 300 && is_array($datos)) {
            return $datos;
        }

        $codigo = (string) ($datos['error']['code'] ?? '');
        log_message('error', '[IA] OpenAI respondió ' . $estado . ' ' . $codigo . ': ' . mb_substr((string) ($datos['error']['message'] ?? ''), 0, 200));

        throw new DomainException(match (true) {
            $estado === 401 => 'La llave de OpenAI no es válida. Revisa que la copiaste completa.',
            $codigo === 'insufficient_quota' => 'Tu cuenta de OpenAI no tiene saldo. Recárgala en platform.openai.com.',
            $estado === 429 => 'OpenAI está recibiendo demasiadas consultas. Intenta en un momento.',
            $estado === 404 || $codigo === 'model_not_found' => 'El modelo elegido no está disponible en tu cuenta de OpenAI. Elige otro.',
            default => 'OpenAI no pudo responder ahora. Intenta de nuevo en unos minutos.',
        });
    }
}
