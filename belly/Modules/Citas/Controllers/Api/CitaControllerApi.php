<?php

namespace Belly\Citas\Controllers\Api;

use App\Controllers\BaseController;

class CitaControllerApi extends BaseController
{
    public function listar()
    {
        return $this->ejecutar(function () {
            $idCliente = (int) ($this->request->getGet('id_cliente') ?? 0);
            $idConversacion = (int) ($this->request->getGet('id_conversacion') ?? 0);
            $desde = trim((string) ($this->request->getGet('desde') ?? ''));
            $hasta = trim((string) ($this->request->getGet('hasta') ?? ''));

            return citas()->listar([
                'id_cliente' => $idCliente > 0 ? $idCliente : null,
                'id_conversacion' => $idConversacion > 0 ? $idConversacion : null,
                'desde' => $desde !== '' ? $desde : null,
                'hasta' => $hasta !== '' ? $hasta : null,
            ]);
        });
    }

    public function ver(int $id)
    {
        return $this->ejecutar(static fn () => citas()->ver($id));
    }

    public function plantillas()
    {
        $idApp = (int) ($this->request->getGet('id_app') ?? 0);
        $idConversacion = (int) ($this->request->getGet('id_conversacion') ?? 0);

        return $this->ejecutar(static fn () => citas()->plantillas($idApp, $idConversacion));
    }

    public function crear()
    {
        return $this->ejecutar(fn () => citas()->crear($this->datos()), 201);
    }

    public function actualizar(int $id)
    {
        return $this->ejecutar(fn () => citas()->actualizar($id, $this->datos()));
    }

    public function cancelar(int $id)
    {
        return $this->ejecutar(static fn () => citas()->cancelar($id));
    }

    /** @return array<string, mixed> */
    private function datos(): array
    {
        $datos = $this->request->getJSON(true);

        return is_array($datos) ? $datos : [];
    }

    private function ejecutar(callable $accion, int $codigoOk = 200)
    {
        try {
            return $this->response->setStatusCode($codigoOk)->setJSON([
                'success' => true,
                'data' => $accion(),
            ]);
        } catch (\DomainException $e) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'error' => $e->getMessage(),
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[CITAS] ' . $e->getMessage());

            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'error' => 'No se pudo completar la operación.',
            ]);
        }
    }
}
