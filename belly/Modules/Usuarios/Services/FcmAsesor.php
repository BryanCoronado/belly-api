<?php

namespace Belly\Usuarios\Services;

/**
 * Envío de notificaciones por Firebase Cloud Messaging (HTTP v1) a la app de asesores.
 * Usa la clave de servicio del proyecto (writable/firebase/belly-asesor.json o env FIREBASE_CREDENTIALS).
 * Nunca debe frenar el flujo de mensajes: si falla, solo se registra.
 */
class FcmAsesor
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @var array<string, mixed>|null */
    private static ?array $credenciales = null;

    private static ?string $accessToken = null;
    private static int $accessExpira = 0;

    public static function disponible(): bool
    {
        return self::credenciales() !== null;
    }

    /**
     * @param list<string> $tokens
     * @param array<string, string|int> $datos
     */
    public static function enviar(array $tokens, string $titulo, string $cuerpo, array $datos): void
    {
        $credenciales = self::credenciales();
        if ($credenciales === null) {
            return;
        }
        $accessToken = self::accessToken($credenciales);
        if ($accessToken === null) {
            return;
        }

        $proyecto = (string) ($credenciales['project_id'] ?? '');
        if ($proyecto === '') {
            return;
        }
        $url = "https://fcm.googleapis.com/v1/projects/{$proyecto}/messages:send";

        $data = [];
        foreach ($datos as $clave => $valor) {
            $data[(string) $clave] = (string) $valor;
        }

        foreach ($tokens as $token) {
            $cuerpoPeticion = [
                'message' => [
                    'token' => $token,
                    'notification' => [
                        'title' => mb_substr($titulo, 0, 80),
                        'body' => mb_substr($cuerpo, 0, 180),
                    ],
                    'data' => $data,
                    'android' => [
                        'priority' => 'HIGH',
                        'notification' => [
                            'channel_id' => 'chat',
                            'sound' => 'default',
                        ],
                    ],
                ],
            ];

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($cuerpoPeticion),
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $accessToken,
                    'Content-Type: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 600,
                CURLOPT_TIMEOUT_MS => 2500,
                CURLOPT_NOSIGNAL => true,
            ]);
            $respuesta = curl_exec($ch);
            $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if (self::tokenMuerto($codigo, (string) $respuesta)) {
                log_message('error', "[PUSH FCM] Token vencido (HTTP {$codigo}), se apaga: " . substr((string) $respuesta, 0, 200));
                (new \Belly\Usuarios\UseCases\DispositivoUseCase())->olvidarToken($token);
            } elseif ($codigo < 200 || $codigo >= 300) {
                log_message('error', "[PUSH FCM] HTTP {$codigo} {$error} " . substr((string) $respuesta, 0, 200));
            } else {
                PushAsesor::traza('FCM aceptó el aviso.');
            }
        }
    }

    /** Solo se apaga el token si Google dice que ya no sirve. Un 400 de formato no lo toca. */
    private static function tokenMuerto(int $codigo, string $respuesta): bool
    {
        if ($codigo === 404) {
            return true;
        }
        if ($codigo !== 400 && $codigo !== 403) {
            return false;
        }
        $texto = strtoupper($respuesta);

        return str_contains($texto, 'UNREGISTERED')
            || str_contains($texto, 'NOT_FOUND')
            || (str_contains($texto, 'INVALID_ARGUMENT') && (str_contains($texto, 'TOKEN') || str_contains($texto, 'REGISTRATION')));
    }

    /** @return array<string, mixed>|null */
    private static function credenciales(): ?array
    {
        if (self::$credenciales !== null) {
            return self::$credenciales;
        }
        $ruta = (string) (env('FIREBASE_CREDENTIALS') ?: WRITEPATH . 'firebase/belly-asesor.json');
        if (! is_file($ruta) || ! is_readable($ruta)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
            return null;
        }
        self::$credenciales = $json;

        return self::$credenciales;
    }

    /** @param array<string, mixed> $credenciales */
    private static function accessToken(array $credenciales): ?string
    {
        if (self::$accessToken !== null && time() < self::$accessExpira - 60) {
            return self::$accessToken;
        }

        $ahora = time();
        $claims = [
            'iss' => $credenciales['client_email'],
            'scope' => self::SCOPE,
            'aud' => $credenciales['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            'iat' => $ahora,
            'exp' => $ahora + 3600,
        ];

        $cabecera = self::base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $cuerpo = self::base64url(json_encode($claims));
        $firma = '';
        if (! openssl_sign("{$cabecera}.{$cuerpo}", $firma, (string) $credenciales['private_key'], OPENSSL_ALGO_SHA256)) {
            log_message('error', '[PUSH FCM] No se pudo firmar el JWT.');

            return null;
        }
        $jwt = "{$cabecera}.{$cuerpo}." . self::base64url($firma);

        $ch = curl_init((string) ($credenciales['token_uri'] ?? 'https://oauth2.googleapis.com/token'));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 800,
            CURLOPT_TIMEOUT_MS => 3000,
            CURLOPT_NOSIGNAL => true,
        ]);
        $respuesta = curl_exec($ch);
        $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $datos = json_decode((string) $respuesta, true);
        if ($codigo < 200 || $codigo >= 300 || ! is_array($datos) || empty($datos['access_token'])) {
            log_message('error', "[PUSH FCM] Token OAuth HTTP {$codigo} " . substr((string) $respuesta, 0, 200));

            return null;
        }

        self::$accessToken = (string) $datos['access_token'];
        self::$accessExpira = $ahora + (int) ($datos['expires_in'] ?? 3600);

        return self::$accessToken;
    }

    private static function base64url(string $dato): string
    {
        return rtrim(strtr(base64_encode($dato), '+/', '-_'), '=');
    }
}
