<?php

namespace Belly\Configuracion\Controllers\Api;

use App\Controllers\BaseController;
use Belly\Configuracion\UseCases\TutorialUseCase;

class TutorialControllerApi extends BaseController
{
    public function publicados()
    {
        try {
            return $this->response->setJSON(['success' => true, 'data' => (new TutorialUseCase())->publicados()]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function listar()
    {
        try {
            return $this->response->setJSON(['success' => true, 'data' => (new TutorialUseCase())->todos()]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function crear()
    {
        try {
            return $this->response->setStatusCode(201)->setJSON([
                'success' => true,
                'data' => (new TutorialUseCase())->guardar($this->cuerpo()),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function actualizar(int $id)
    {
        try {
            return $this->response->setJSON(['success' => true, 'data' => (new TutorialUseCase())->guardar($this->cuerpo(), $id)]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function eliminar(int $id)
    {
        try {
            (new TutorialUseCase())->eliminar($id);

            return $this->response->setJSON(['success' => true]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function ordenar()
    {
        try {
            $ids = $this->cuerpo()['ids'] ?? [];

            return $this->response->setJSON(['success' => true, 'data' => (new TutorialUseCase())->ordenar(is_array($ids) ? array_values($ids) : [])]);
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
        $codigo = str_contains($mensaje, 'Solo el dueño') ? 403 : 400;

        return $this->response->setStatusCode($codigo)->setJSON(['success' => false, 'error' => $mensaje]);
    }
}
