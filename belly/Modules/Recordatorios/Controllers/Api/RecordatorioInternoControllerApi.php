<?php

namespace Belly\Recordatorios\Controllers\Api;

use App\Controllers\BaseController;

/** Endpoint interno: el socket dispara los recordatorios cuya hora ya llegó. */
class RecordatorioInternoControllerApi extends BaseController
{
    public function procesar()
    {
        $clave = trim((string) env('SOCKET_CLAVE', ''));
        $recibida = (string) $this->request->getHeaderLine('X-Socket-Clave');

        if ($clave === '' || ! hash_equals($clave, $recibida)) {
            return $this->response->setStatusCode(401)->setJSON(['ok' => false]);
        }

        try {
            helper('vip2system');

            return $this->response->setJSON(['ok' => true, 'lanzados' => recordatorios()->procesarPendientes()]);
        } catch (\Throwable $e) {
            log_message('error', '[RECORDATORIOS] Procesar pendientes: ' . $e->getMessage());

            return $this->response->setStatusCode(500)->setJSON(['ok' => false]);
        }
    }
}
