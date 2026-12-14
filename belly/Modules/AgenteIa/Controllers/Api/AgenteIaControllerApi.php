<?php

namespace Belly\AgenteIa\Controllers\Api;

use App\Controllers\BaseController;
use Belly\Services\HojaCalculo;
use CodeIgniter\HTTP\Exceptions\HTTPException;

class AgenteIaControllerApi extends BaseController
{
    public function estado()
    {
        return $this->ejecutar(static fn () => agentes_ia()->estado());
    }

    public function conectar()
    {
        return $this->ejecutar(function () {
            $datos = $this->datos();

            return agentes_ia()->conectar($datos['api_key'] ?? '', $datos['nombre'] ?? null);
        });
    }

    public function desconectar()
    {
        return $this->ejecutar(static function () {
            agentes_ia()->desconectar();

            return ['conectada' => false, 'llaves' => []];
        });
    }

    public function eliminarLlave(int $id)
    {
        return $this->ejecutar(static fn () => agentes_ia()->eliminarLlave($id));
    }

    public function obtener(int $id)
    {
        return $this->ejecutar(static fn () => agentes_ia()->obtener($id));
    }

    public function crear()
    {
        return $this->ejecutar(fn () => agentes_ia()->crear($this->datos()), 201);
    }

    public function actualizar(int $id)
    {
        return $this->ejecutar(fn () => agentes_ia()->actualizar($id, $this->datos()));
    }

    public function eliminar(int $id)
    {
        return $this->ejecutar(static function () use ($id) {
            agentes_ia()->eliminar($id);

            return ['eliminado' => true];
        });
    }

    public function probar(int $id)
    {
        return $this->ejecutar(function () use ($id) {
            $datos = $this->datos();

            return agentes_ia()->probar($id, $datos['charla'] ?? [], $datos['contexto'] ?? null);
        });
    }

    public function referencias()
    {
        return $this->ejecutar(fn () => service('BaseReferenciasUseCase')->referencias($this->request->getGet('q'), $this->request->getGet('pagina')));
    }

    public function guardarReferencia()
    {
        return $this->ejecutar(function () {
            service('BaseReferenciasUseCase')->guardarReferencia($this->datos());

            return ['guardado' => true];
        });
    }

    public function eliminarReferencia(int $id)
    {
        return $this->ejecutar(static function () use ($id) {
            service('BaseReferenciasUseCase')->eliminarReferencia($id);

            return ['eliminado' => true];
        });
    }

    public function importarReferencias()
    {
        return $this->ejecutar(function () {
            $archivo = $this->request->getFile('archivo');
            if ($archivo !== null && $archivo->isValid()) {
                return service('BaseReferenciasUseCase')->importar(HojaCalculo::desdeArchivo($archivo->getTempName(), $archivo->getClientName()));
            }

            return service('BaseReferenciasUseCase')->importar($this->datos()['csv'] ?? '');
        });
    }

    public function pendientes()
    {
        return $this->ejecutar(fn () => service('BaseReferenciasUseCase')->pendientes($this->request->getGet('estado')));
    }

    public function registrarPendiente(int $id)
    {
        return $this->ejecutar(function () use ($id) {
            service('BaseReferenciasUseCase')->registrarPendiente($id, $this->datos());

            return ['registrado' => true];
        });
    }

    public function descartarPendiente(int $id)
    {
        return $this->ejecutar(static function () use ($id) {
            service('BaseReferenciasUseCase')->descartarPendiente($id);

            return ['descartado' => true];
        });
    }

    /** Para cualquier asesor con acceso al chat (no solo administradores). */
    public function resumenConversacion(int $idConversacion)
    {
        return $this->ejecutar(static fn () => service('BaseReferenciasUseCase')->resumenConversacion($idConversacion));
    }

    public function delegarConversacion(int $idConversacion)
    {
        return $this->ejecutar(function () use ($idConversacion) {
            conversaciones()->exigirAcceso($idConversacion);
            $idEmpresa = id_empresa_sesion();
            if ($idEmpresa === null) {
                throw new \DomainException('Sesión inválida.');
            }
            $datos = $this->datos();
            $idAgente = isset($datos['id_agente']) ? (int) $datos['id_agente'] : null;
            $idUsuario = id_usuario_sesion() ?? 0;

            return atencion_ia()->delegarDesdeAsesor($idEmpresa, $idConversacion, $idAgente, $idUsuario);
        });
    }

    public function retirarConversacion(int $idConversacion)
    {
        return $this->ejecutar(function () use ($idConversacion) {
            conversaciones()->exigirAcceso($idConversacion);
            $idEmpresa = id_empresa_sesion();
            $idUsuario = id_usuario_sesion();
            if ($idEmpresa === null || $idUsuario === null) {
                throw new \DomainException('Sesión inválida.');
            }

            return atencion_ia()->retirarPorAsesor($idEmpresa, $idConversacion, $idUsuario);
        });
    }

    public function agregarConocimiento(int $idAgente)
    {
        return $this->ejecutar(fn () => agentes_ia()->agregarConocimiento($idAgente, $this->datos()), 201);
    }

    public function actualizarConocimiento(int $idAgente, int $id)
    {
        return $this->ejecutar(fn () => agentes_ia()->actualizarConocimiento($idAgente, $id, $this->datos()));
    }

    public function eliminarConocimiento(int $idAgente, int $id)
    {
        return $this->ejecutar(static fn () => agentes_ia()->eliminarConocimiento($idAgente, $id));
    }

    /** @return array<string, mixed> */
    private function datos(): array
    {
        try {
            $datos = $this->request->getJSON(true);
        } catch (HTTPException) {
            throw new \InvalidArgumentException('Los datos llegaron incompletos. Recarga la página e inténtalo de nuevo.');
        }

        return is_array($datos) ? $datos : [];
    }

    private function ejecutar(callable $accion, int $codigoOk = 200)
    {
        try {
            return $this->response->setStatusCode($codigoOk)->setJSON(['success' => true, 'data' => $accion()]);
        } catch (\InvalidArgumentException|\DomainException $e) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            log_message('error', '[IA] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());

            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'error' => 'No se pudo completar la acción.']);
        }
    }
}
