<?php

namespace Belly\Configuracion\Controllers\Api;

use App\Controllers\BaseController;
use Belly\Configuracion\UseCases\AdicionalUseCase;

class AdicionalControllerApi extends BaseController
{
    public function listar()
    {
        try {
            $codigo = $this->request->getGet('codigo_pais');

            return $this->response->setJSON([
                'success' => true,
                'data' => (new AdicionalUseCase())->listar(is_string($codigo) ? $codigo : null),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function crear()
    {
        try {
            return $this->response->setStatusCode(201)->setJSON([
                'success' => true,
                'data' => (new AdicionalUseCase())->guardar($this->cuerpo()),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function actualizar(int $id)
    {
        try {
            return $this->response->setJSON([
                'success' => true,
                'data' => (new AdicionalUseCase())->guardar($this->cuerpo(), $id),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function eliminar(int $id)
    {
        try {
            (new AdicionalUseCase())->eliminar($id);

            return $this->response->setJSON(['success' => true]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function contratar(int $id)
    {
        try {
            return $this->response->setJSON([
                'success' => true,
                'data' => (new AdicionalUseCase())->contratar($id, $this->cuerpo()),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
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
        $mensaje = $e->getMessage();
        $codigo = str_contains($mensaje, 'No autorizado') || str_contains($mensaje, 'Solo el administrador') ? 403 : 400;

        return $this->response->setStatusCode($codigo)->setJSON([
            'success' => false,
            'error' => $mensaje,
        ]);
    }
}
