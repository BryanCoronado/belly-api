<?php

namespace Belly\Configuracion\Controllers\Api;

use App\Controllers\BaseController;
use Belly\Configuracion\UseCases\SuscripcionUseCase;

class SuscripcionControllerApi extends BaseController
{
    public function renovacion()
    {
        try {
            $datos = $this->cuerpo();

            return $this->response->setJSON([
                'success' => true,
                'data' => (new SuscripcionUseCase())->cambiarRenovacion(filter_var($datos['renovar'] ?? true, FILTER_VALIDATE_BOOLEAN)),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function detalle(int $idEmpresa)
    {
        try {
            return $this->response->setJSON([
                'success' => true,
                'data' => (new SuscripcionUseCase())->detalleOperador($idEmpresa),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function accion(int $idEmpresa, string $accion)
    {
        try {
            return $this->response->setJSON([
                'success' => true,
                'data' => (new SuscripcionUseCase())->accionOperador($idEmpresa, $accion, $this->cuerpo()),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    /** Endpoint interno: solo el servidor de tiempo real conoce la clave. */
    public function procesar()
    {
        $clave = trim((string) env('SOCKET_CLAVE', ''));
        $recibida = (string) $this->request->getHeaderLine('X-Socket-Clave');
        if ($clave === '' || ! hash_equals($clave, $recibida)) {
            return $this->response->setStatusCode(401)->setJSON(['ok' => false]);
        }

        try {
            helper('vip2system');

            return $this->response->setJSON(['ok' => true, 'cambios' => (new SuscripcionUseCase())->procesarTodas()]);
        } catch (\Throwable $e) {
            log_message('error', '[SUSCRIPCION] Procesar: ' . $e->getMessage());

            return $this->response->setStatusCode(500)->setJSON(['ok' => false]);
        }
    }

    /** @return array<string, mixed> */
    private function cuerpo(): array
    {
        $datos = $this->request->getJSON(true);

        return is_array($datos) ? $datos : [];
    }

    private function error(\Throwable $e)
    {
        $codigo = str_contains($e->getMessage(), 'No autorizado') || str_contains($e->getMessage(), 'Solo el')
            ? 403
            : 400;

        return $this->response->setStatusCode($codigo)->setJSON([
            'success' => false,
            'error' => $e->getMessage(),
        ]);
    }
}
