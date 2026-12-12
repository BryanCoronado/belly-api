<?php

namespace Belly\Configuracion\UseCases;

use Belly\Configuracion\Entities\PlanEntity;
use Belly\Configuracion\Models\PlanModel;
use Belly\Services\Autorizacion;
use Belly\Services\CupoPlan;
use Belly\Services\ModulosPlan;

class PlanUseCase
{
    /** @return array<int, array<string, mixed>> */
    public function listar(?string $codigoPais = null): array
    {
        $this->exigir();
        $filas = (new PlanModel())->orderBy('orden', 'ASC')->orderBy('id', 'ASC')->findAll();
        $cambio = new \Belly\Services\CambioMoneda();

        return array_map(function (PlanEntity $plan) use ($cambio, $codigoPais): array {
            $fila = $this->presentar($plan);
            if ($codigoPais === null || trim($codigoPais) === '') {
                return $fila;
            }

            return $cambio->aplicarCodigoPais($fila, $codigoPais);
        }, $filas);
    }

    /** Planes activos, para que la empresa los vea en Membresía. */
    public function catalogoActivo(): array
    {
        return array_map(fn (PlanEntity $plan) => $this->presentar($plan), $this->publicos());
    }

    /** Planes que se pueden elegir al crear la cuenta, con el precio del país. Incluye colaborador. */
    public function catalogoRegistro(?string $codigoPais = null): array
    {
        $filas = (new PlanModel())->where('activo', 1)->orderBy('orden', 'ASC')->orderBy('id', 'ASC')->findAll();
        $cambio = new \Belly\Services\CambioMoneda();
        $codigo = trim((string) $codigoPais);

        return array_map(function (PlanEntity $plan) use ($cambio, $codigo): array {
            $fila = $this->presentar($plan);

            return $codigo === '' ? $fila : $cambio->aplicarCodigoPais($fila, $codigo);
        }, $filas);
    }

    /** @param array<string, mixed> $datos */
    public function guardar(array $datos, ?int $id = null): array
    {
        $this->exigir();
        $modelo = new PlanModel();
        $plan = $id ? $modelo->find($id) : new PlanEntity();
        if ($id && ! $plan instanceof PlanEntity) {
            throw new \Exception('No encontramos ese plan.');
        }

        $clave = $this->clave((string) ($datos['clave'] ?? $plan->clave ?? $datos['nombre'] ?? ''));
        if ($clave === '') {
            throw new \Exception('El plan necesita un nombre corto.');
        }
        $ocupada = $modelo->where('clave', $clave);
        if ($id) {
            $ocupada->where('id !=', $id);
        }
        if ($ocupada->first() !== null) {
            throw new \Exception('Ya hay un plan con esa clave.');
        }

        $plan->clave = $clave;
        $plan->nombre = trim((string) ($datos['nombre'] ?? '')) ?: ucfirst($clave);
        $plan->descripcion = trim((string) ($datos['descripcion'] ?? ''));
        $plan->precio_mensual = max(0, (float) ($datos['precio_mensual'] ?? 0));
        $plan->moneda = strtoupper(substr(trim((string) ($datos['moneda'] ?? 'PEN')), 0, 3)) ?: 'PEN';
        $plan->max_conversaciones = max(0, (int) ($datos['max_conversaciones'] ?? 0));
        $plan->max_equipos = max(0, (int) ($datos['max_equipos'] ?? 0));
        $plan->max_personas_equipo = max(0, (int) ($datos['max_personas_equipo'] ?? 0));
        $plan->max_personas = max(0, (int) ($datos['max_personas'] ?? 0));
        $plan->max_flujos = max(0, (int) ($datos['max_flujos'] ?? 0));
        $plan->max_envios = max(0, (int) ($datos['max_envios'] ?? 0));
        $plan->max_numeros = max(0, (int) ($datos['max_numeros'] ?? 1));

        $db = db_connect();
        if (array_key_exists('modulos', $datos)) {
            $modulos = ModulosPlan::normalizar($datos['modulos']);
        } else {
            $modulos = ModulosPlan::deFila(['clave' => $clave, 'modulos' => $plan->modulos ?? null, 'incluye_agente_ia' => $plan->incluye_agente_ia ?? 0]);
            if (array_key_exists('incluye_agente_ia', $datos)) {
                $modulos = ModulosPlan::coherente(['ia' => filter_var($datos['incluye_agente_ia'], FILTER_VALIDATE_BOOLEAN)] + $modulos);
            }
        }
        $colaborador = $db->fieldExists('colaborador', 'plan')
            && filter_var($datos['colaborador'] ?? ($plan->colaborador ?? false), FILTER_VALIDATE_BOOLEAN);
        if ($colaborador) {
            $modulos = ModulosPlan::todos();
        }
        if ($db->fieldExists('modulos', 'plan')) {
            $plan->modulos = json_encode($modulos);
        }
        if ($db->fieldExists('colaborador', 'plan')) {
            $plan->colaborador = $colaborador ? 1 : 0;
        }
        $plan->incluye_agente_ia = $modulos['ia'] ? 1 : 0;

        if ($db->fieldExists('dias_prueba', 'plan')) {
            $plan->dias_prueba = max(0, (int) ($datos['dias_prueba'] ?? 6));
            $plan->max_plantillas = max(0, (int) ($datos['max_plantillas'] ?? 0));
            $plan->max_productos = max(0, (int) ($datos['max_productos'] ?? 0));
            $plan->max_familias = max(0, (int) ($datos['max_familias'] ?? 0));
            $plan->max_respuestas = max(0, (int) ($datos['max_respuestas'] ?? 0));
        }
        if (array_key_exists('incluye', $datos) && db_connect()->fieldExists('incluye', 'plan')) {
            $plan->incluye = \Belly\Services\CupoPlan::texto($datos['incluye']);
        }
        $plan->activo = filter_var($datos['activo'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $plan->orden = (int) ($datos['orden'] ?? 0);
        if ($colaborador) {
            $campos = ['max_conversaciones', 'max_equipos', 'max_personas_equipo', 'max_personas', 'max_flujos', 'max_envios', 'max_numeros'];
            if ($db->fieldExists('dias_prueba', 'plan')) {
                array_push($campos, 'dias_prueba', 'max_plantillas', 'max_productos', 'max_familias', 'max_respuestas');
            }
            foreach ($campos as $campo) {
                $plan->{$campo} = 0;
            }
            $plan->precio_mensual = 0;
        }

        if (! $modelo->save($plan)) {
            throw new \Exception('No se pudo guardar el plan.');
        }

        return $this->presentar($modelo->find((int) ($id ?: $modelo->insertID)));
    }

    /** @return list<array{codigo: string, pais: string, moneda: string, monto: float|null}> */
    public function vistaMonedas(float $monto, string $moneda): array
    {
        $this->exigir();

        return (new \Belly\Services\CambioMoneda())->vistas($monto, $moneda);
    }

    public function eliminar(int $id): void
    {
        $this->exigir();
        $usos = db_connect()->table('empresa')->where('id_plan', $id)->where('deleted_at', null)->countAllResults();
        if ($usos > 0) {
            throw new \Exception('Hay empresas en este plan. Cámbialas antes de borrarlo.');
        }
        (new PlanModel())->delete($id);
    }

    /** @param array<string, mixed> $datos */
    public function asignar(int $idEmpresa, array $datos): array
    {
        $this->exigir();
        $idPlan = (int) ($datos['id_plan'] ?? 0);
        $plan = (new PlanModel())->find($idPlan);
        if (! $plan instanceof PlanEntity) {
            throw new \Exception('No encontramos ese plan.');
        }
        $empresa = empresa()->buscarActivaPorId($idEmpresa) ?? (new \Belly\Configuracion\Models\EmpresaModel())->find($idEmpresa);
        if ($empresa === null) {
            throw new \Exception('No encontramos esa empresa.');
        }
        if (Autorizacion::esEmpresaDueño($idEmpresa)) {
            throw new \Exception('El dueño no es una empresa del CRM.');
        }

        (new \Belly\Configuracion\Models\EmpresaModel())->update($idEmpresa, [
            'id_plan' => $idPlan,
            'plan' => $plan->clave,
        ]);

        $presentado = $this->presentar($plan);
        (new PagoUseCase())->asegurarCargoMes($idEmpresa, $presentado);

        return [
            'id' => $idEmpresa,
            'id_plan' => $idPlan,
            'plan' => $presentado,
        ];
    }

    /** @return array<string, mixed> */
    private function presentar(PlanEntity $plan): array
    {
        return (new CupoPlan())->presentar($plan) + [
            'activo' => (int) $plan->activo === 1,
            'orden' => (int) $plan->orden,
        ];
    }

    /** Planes que se ofrecen: activos y que no son de colaborador. @return list<PlanEntity> */
    private function publicos(): array
    {
        $consulta = (new PlanModel())->where('activo', 1);
        if (db_connect()->fieldExists('colaborador', 'plan')) {
            $consulta->where('colaborador', 0);
        }

        return $consulta->orderBy('orden', 'ASC')->orderBy('id', 'ASC')->findAll();
    }

    private function clave(string $origen): string
    {
        $clave = strtolower(trim($origen));
        $clave = preg_replace('/[^a-z0-9]+/', '-', $clave) ?? '';

        return trim($clave, '-');
    }

    private function exigir(): void
    {
        Autorizacion::exigirOperadorPlataforma('No autorizado para administrar planes.');
    }
}
