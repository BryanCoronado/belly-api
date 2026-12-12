<?php

namespace Belly\Filters;

use Belly\Services\ModulosPlan;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use stdClass;

class AuthFilter implements FilterInterface {

    /**
     * Do whatever processing this filter needs to do.
     * By default it should not return anything during
     * normal execution. However, when an abnormal state
     * is found, it should return an instance of
     * CodeIgniter\HTTP\Response. If it does, script
     * execution will end and that Response will be
     * sent back to the client, allowing for error pages,
     * redirects, etc.
     *
     * @param RequestInterface $request
     * @param array|null       $arguments
     *
     * @return RequestInterface|ResponseInterface|string|void
     */
    public function before(RequestInterface $request, $arguments = null) {

        $token = null;
        $uso = 'sesion';
        $authorization = $request->header('Authorization');

        if (isset($authorization) && ! empty($authorization)) {
            $parts = explode(' ', $authorization->getValue());
            $token = $parts[1] ?? null;
        }

        if (empty($token) && strtoupper($request->getMethod()) === 'GET' && $this->esRutaDescarga($request)) {
            $queryToken = $request->getGet('access_token');
            if (is_string($queryToken) && $queryToken !== '') {
                $token = $queryToken;
                $uso = 'descarga';
            }
        }

        if (empty($token)) {
            return $this->unAuthorizedResponse(lang('Auth.headerAuthorized'));
        }

        try {
            if (! auth()->isValid($token, $uso)) {
                throw new \Exception(lang('Auth.tokenInvalido'));
            }

            $desdeAppAsesor = strtolower(trim((string) $request->getHeaderLine('X-Belly-Client'))) === 'asesor-app';
            if ($desdeAppAsesor && $uso === 'sesion') {
                $usuario = auth()->getUsuario();
                $idUsuario = (int) ($usuario->id ?? 0);
                $idEmpresa = (int) (id_empresa_sesion() ?? ($usuario->id_empresa ?? 0));
                if (! ModulosPlan::permite($idEmpresa, 'app')) {
                    return $this->planResponse('app');
                }
                if (! empresa()->usuarioPuedeUsarAppAsesor($idUsuario, $idEmpresa)) {
                    return service('response')->setJSON([
                        'status' => ResponseInterface::HTTP_FORBIDDEN,
                        'error' => 'AuthFilter',
                        'messages' => [
                            'error' => 'Tu acceso a la app fue bloqueado o la app está desactivada.',
                        ],
                    ])->setStatusCode(ResponseInterface::HTTP_FORBIDDEN);
                }
            }

            if ($uso === 'sesion') {
                $bloqueo = $this->bloqueoPorSuscripcion($request);
                if ($bloqueo !== null) {
                    return $bloqueo;
                }
            }

            if ($uso === 'sesion') {
                $modulo = ModulosPlan::moduloDeRuta($this->rutaV1($request));
                if ($modulo !== null) {
                    $idEmpresa = (int) (id_empresa_sesion() ?? (auth()->getUsuario()->id_empresa ?? 0));
                    if (! ModulosPlan::permite($idEmpresa, $modulo)) {
                        return $this->planResponse($modulo);
                    }
                }
            }

            return $request;
        } catch (\Exception $exc) {
            return $this->unAuthorizedResponse($exc->getMessage());
        }
    }

    /**
     * Allows After filters to inspect and modify the response
     * object as needed. This method does not allow any way
     * to stop execution of other after filters, short of
     * throwing an Exception or Error.
     *
     * @param RequestInterface  $request
     * @param ResponseInterface $response
     * @param array|null        $arguments
     *
     * @return ResponseInterface|void
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null) {
        //
    }

    private function esRutaDescarga(RequestInterface $request): bool
    {
        $ruta = strtolower($request->getUri()->getPath());

        return str_contains($ruta, '/descarga') || str_contains($ruta, '/archivo');
    }

    /**
     * Suscripción suspendida o cancelada: el admin solo puede ver Membresía y pagar (402);
     * los asesores quedan fuera (401) hasta que la empresa pague.
     */
    private function bloqueoPorSuscripcion(RequestInterface $request): ?ResponseInterface
    {
        $usuario = auth()->getUsuario();
        if (\Belly\Services\Autorizacion::esOperadorDe($usuario) || auth()->impersonando()) {
            return null;
        }
        $idEmpresa = (int) (id_empresa_sesion() ?? ($usuario->id_empresa ?? 0));
        $estado = (new \Belly\Services\EstadoCuenta())->estado($idEmpresa);
        if (! in_array($estado, \Belly\Configuracion\UseCases\SuscripcionUseCase::BLOQUEADAS, true)) {
            return null;
        }

        $ruta = $this->rutaV1($request);
        $esAdmin = (int) ($usuario->sudo ?? 0) === 1;
        if (! $esAdmin) {
            if (str_starts_with($ruta, 'auth/')) {
                return null;
            }

            return $this->unAuthorizedResponse(self::textoSuspendida($estado, false));
        }
        if ($this->libreConCuentaVencida($ruta)) {
            return null;
        }

        return service('response')->setJSON([
            'status' => ResponseInterface::HTTP_PAYMENT_REQUIRED,
            'error' => 'CuentaSuspendida',
            'estado' => $estado,
            'messages' => [
                'error' => self::textoSuspendida($estado, true),
            ],
        ])->setStatusCode(ResponseInterface::HTTP_PAYMENT_REQUIRED);
    }

    public static function textoSuspendida(?string $estado, bool $esAdmin): string
    {
        if ($esAdmin) {
            return $estado === 'cancelada'
                ? 'Tu suscripción está cancelada. Elige un plan y paga en Membresía para volver a usar Belly.'
                : 'Tu cuenta está suspendida por falta de pago. Paga en Membresía para seguir.';
        }

        return $estado === 'cancelada'
            ? 'La suscripción de tu empresa está cancelada. Avísale al administrador.'
            : 'La cuenta de tu empresa está suspendida por falta de pago. Avísale al administrador.';
    }

    /** Lo que necesita Membresía para mostrar la deuda y pagarla. */
    private function libreConCuentaVencida(string $ruta): bool
    {
        foreach (['auth/', 'perfil', 'empresa/pagos', 'empresa/cupo', 'empresa/modo', 'empresa/suscripcion', 'empresa/adicionales', 'integraciones/whatsapp/costos', 'integraciones/whatsapp/conectado'] as $libre) {
            if (str_starts_with($ruta, $libre)) {
                return true;
            }
        }

        return false;
    }

    private function rutaV1(RequestInterface $request): string
    {
        $ruta = strtolower($request->getUri()->getPath());
        $pos = strpos($ruta, 'v1/');

        return $pos === false ? ltrim($ruta, '/') : substr($ruta, $pos + 3);
    }

    private function planResponse(string $modulo)
    {
        return service('response')->setJSON([
            'status' => ResponseInterface::HTTP_FORBIDDEN,
            'error' => 'Plan',
            'messages' => [
                'error' => ModulosPlan::mensaje($modulo),
            ],
        ])->setStatusCode(ResponseInterface::HTTP_FORBIDDEN);
    }

    private function unAuthorizedResponse(string $messages) {
        return service('response')->setJSON([
                    'status' => ResponseInterface::HTTP_UNAUTHORIZED,
                    'error' => 'AuthFilter',
                    'messages' => [
                        'error' => $messages
                    ],
                ])->setStatusCode(ResponseInterface::HTTP_UNAUTHORIZED);
    }
}
