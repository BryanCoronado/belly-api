<?php

namespace Belly\Recordatorios\Controllers\Api;

use App\Controllers\BaseController;

class RecordatorioControllerApi extends BaseController
{
    public function listar()
    {
        return $this->ejecutar(static fn () => recordatorios()->listar());
    }

    public function ver(int $id)
    {
        return $this->ejecutar(static fn () => recordatorios()->ver($id));
    }

    public function audiencia()
    {
        return $this->ejecutar(function () {
            $datos = $this->datos();
            $modo = (string) ($datos['modo'] ?? '');
            if (! in_array($modo, ['texto', 'plantilla'], true)) {
                $modo = null;
            }

            return recordatorios()->audiencia((array) ($datos['filtros'] ?? []), $modo);
        });
    }

    public function plantillas()
    {
        return $this->ejecutar(static fn () => recordatorios()->plantillas());
    }

    public function crear()
    {
        return $this->ejecutar(fn () => recordatorios()->crear($this->datos()), 201);
    }

    public function cancelar(int $id)
    {
        return $this->ejecutar(static fn () => recordatorios()->cancelar($id));
    }

    public function reintentar(int $id)
    {
        return $this->ejecutar(static fn () => recordatorios()->reintentar($id));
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
            log_message('error', '[RECORDATORIOS] ' . $e->getMessage());

            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'error' => 'No se pudo completar la operación.',
            ]);
        }
    }
}
