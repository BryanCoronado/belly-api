<?php

namespace Belly\Configuracion\Controllers\Api;

use App\Controllers\BaseController;
use Belly\Configuracion\UseCases\PlanUseCase;

class PlanControllerApi extends BaseController
{
    public function vistaMonedas()
    {
        try {
            $monto = (float) ($this->request->getGet('monto') ?? 0);
            $moneda = (string) ($this->request->getGet('moneda') ?? 'PEN');

            return $this->response->setJSON([
                'success' => true,
                'data' => (new PlanUseCase())->vistaMonedas($monto, $moneda),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function listar()
    {
        try {
            return $this->response->setJSON([
                'success' => true,
                'data' => (new PlanUseCase())->listar($this->codigoPais()),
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
                'data' => (new PlanUseCase())->guardar($this->cuerpo()),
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
                'data' => (new PlanUseCase())->guardar($this->cuerpo(), $id),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function eliminar(int $id)
    {
        try {
            (new PlanUseCase())->eliminar($id);

            return $this->response->setJSON(['success' => true]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    public function asignar(int $idEmpresa)
    {
        try {
            return $this->response->setJSON([
                'success' => true,
                'data' => (new PlanUseCase())->asignar($idEmpresa, $this->cuerpo()),
            ]);
        } catch (\Throwable $e) {
            return $this->error($e);
        }
    }

    private function codigoPais(): ?string
    {
        $codigo = $this->request->getGet('codigo_pais');

        return is_string($codigo) ? $codigo : null;
    }

    /** @return array<string, mixed> */
    private function cuerpo(): array
    {
        $datos = $this->request->getJSON(true);

        return is_array($datos) ? $datos : [];
    }

    private function error(\Throwable $e)
    {
        $codigo = str_contains($e->getMessage(), 'No autorizado') ? 403 : 400;

        return $this->response->setStatusCode($codigo)->setJSON([
            'success' => false,
            'error' => $e->getMessage(),
        ]);
    }
}
