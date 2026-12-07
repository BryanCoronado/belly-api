<?php

namespace Belly\Services;

use Belly\Configuracion\Entities\PlanEntity;
use Belly\Configuracion\Models\PlanModel;

/**
 * Límites del plan de una empresa. 0 = sin tope.
 */
class CupoPlan
{
    /** Plan con lo que sumaron los adicionales. */
    public function deEmpresa(?int $idEmpresa = null): array
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);
        $plan = $this->planBase($id);

        if (! $plan['colaborador']) {
            foreach ((new \Belly\Configuracion\UseCases\AdicionalUseCase())->extras($id) as $campo => $unidades) {
                if ($campo === 'incluye_agente_ia') {
                    $plan['modulos']['ia'] = $plan['modulos']['ia'] || $unidades > 0;
                } elseif ((int) ($plan[$campo] ?? 0) > 0) {
                    $plan[$campo] = (int) $plan[$campo] + $unidades;
                }
            }
        }

        $plan['modulos'] = Autorizacion::esEmpresaDueño($id) ? ModulosPlan::todos() : ModulosPlan::coherente($plan['modulos']);
        $plan['incluye_agente_ia'] = $plan['modulos']['ia'];

        return $plan;
    }

    /** @return array<string, mixed> */
    public function planBase(?int $idEmpresa = null): array
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);

        return $this->presentar($this->planDe($id));
    }

    /** @return array{plan: array<string, mixed>, uso: array<string, int>, desde: array<string, string>} */
    public function resumen(?int $idEmpresa = null): array
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);

        return [
            'plan' => $this->deEmpresa($id),
            'uso' => $this->uso($id),
            'desde' => ModulosPlan::desde(),
        ];
    }

    /** @return array<string, int> */
    public function uso(int $idEmpresa): array
    {
        if ($idEmpresa <= 0) {
            return $this->usoVacio();
        }

        $db = db_connect();
        $mes = date('Y-m-01 00:00:00');

        $personas = (int) $db->table('usuario')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->countAllResults();
        $equipos = (int) $db->table('grupo_usuario')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->countAllResults();
        $flujos = $db->tableExists('flujo')
            ? (int) $db->table('flujo')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->countAllResults()
            : 0;
        $conversaciones = $db->tableExists('conversacion')
            ? (int) $db->table('conversacion')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->where('created_at >=', $mes)->countAllResults()
            : 0;
        $envios = $db->tableExists('envio_masivo')
            ? (int) $db->table('envio_masivo')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->where('created_at >=', $mes)->countAllResults()
            : 0;
        $numeros = $db->tableExists('app')
            ? (int) $db->table('app')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->where('phone_number_id !=', '')->countAllResults()
            : 0;
        $plantillas = $db->tableExists('plantilla_meta')
            ? (int) $db->table('plantilla_meta')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->countAllResults()
            : 0;
        $productos = $db->tableExists('producto')
            ? (int) $db->table('producto')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->countAllResults()
            : 0;
        $familias = $db->tableExists('familia_producto')
            ? (int) $db->table('familia_producto')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->countAllResults()
            : 0;
        $respuestas = $db->tableExists('plantilla_rapida')
            ? (int) $db->table('plantilla_rapida')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->countAllResults()
            : 0;

        return [
            'conversaciones' => $conversaciones,
            'equipos' => $equipos,
            'personas' => $personas,
            'flujos' => $flujos,
            'envios' => $envios,
            'numeros' => $numeros,
            'plantillas' => $plantillas,
            'productos' => $productos,
            'familias' => $familias,
            'respuestas' => $respuestas,
        ];
    }

    public function exigirPersonas(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'personas', 'max_personas', 'Este plan no admite más personas. Sube de plan o quita a alguien.');
    }

    public function exigirEquipo(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'equipos', 'max_equipos', 'Este plan no admite más grupos.');
    }

    public function exigirMiembrosEquipo(int $cantidad, ?int $idEmpresa = null): void
    {
        $plan = $this->deEmpresa($idEmpresa);
        $tope = (int) $plan['max_personas_equipo'];
        if ($tope > 0 && $cantidad > $tope) {
            throw new \DomainException('Este plan admite hasta ' . $tope . ' personas en cada grupo.');
        }
    }

    public function exigirFlujos(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'flujos', 'max_flujos', 'Este plan no admite más flujos.');
    }

    public function exigirConversacion(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'conversaciones', 'max_conversaciones', 'Llegaste al cupo de conversaciones de este mes.');
    }

    public function exigirEnvio(?int $idEmpresa = null): void
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);
        ModulosPlan::exigir($id, 'envios');
        $this->exigirTope($id, 'envios', 'max_envios', 'Este plan no admite más campañas de envío masivo este mes.');
    }

    public function exigirPlantillas(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'plantillas', 'max_plantillas', 'Este plan no admite más plantillas de Meta.');
    }

    public function exigirProductos(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'productos', 'max_productos', 'Este plan no admite más productos.');
    }

    public function exigirFamilias(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'familias', 'max_familias', 'Este plan no admite más familias de productos.');
    }

    public function exigirRespuestas(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'respuestas', 'max_respuestas', 'Este plan no admite más respuestas rápidas.');
    }

    public function exigirNumero(?int $idEmpresa = null): void
    {
        $this->exigirTope($idEmpresa, 'numeros', 'max_numeros', 'Este plan no admite más números de WhatsApp.');
    }

    public function exigirAgenteIa(?int $idEmpresa = null): void
    {
        $plan = $this->deEmpresa($idEmpresa);
        if (! $plan['incluye_agente_ia']) {
            throw new \DomainException('El asistente IA no está en este plan.');
        }
    }

    private function exigirTope(?int $idEmpresa, string $campoUso, string $campoMax, string $mensaje): void
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);
        $plan = $this->deEmpresa($id);
        $tope = (int) $plan[$campoMax];
        if ($tope <= 0) {
            return;
        }
        if ($this->uso($id)[$campoUso] >= $tope) {
            throw new \DomainException($mensaje);
        }
    }

    private function planDe(int $idEmpresa): ?PlanEntity
    {
        if ($idEmpresa <= 0 || ! db_connect()->tableExists('plan')) {
            return null;
        }

        $fila = db_connect()->table('empresa')->select('id_plan')->where('id', $idEmpresa)->get()->getRowArray();
        $idPlan = (int) ($fila['id_plan'] ?? 0);
        if ($idPlan <= 0) {
            $primero = (new PlanModel())
                ->where('activo', 1)
                ->orderBy('orden', 'ASC')
                ->orderBy('precio_mensual', 'ASC')
                ->first();

            return $primero instanceof PlanEntity ? $primero : (new PlanModel())->where('clave', 'gratis')->first();
        }

        $plan = (new PlanModel())->find($idPlan);

        return $plan instanceof PlanEntity ? $plan : null;
    }

    /** @return array<string, mixed> */
    public function presentar(?PlanEntity $plan): array
    {
        if ($plan === null) {
            return [
                'id' => 0,
                'clave' => 'gratis',
                'nombre' => 'Prueba',
                'descripcion' => 'Para conocer Belly con tu WhatsApp, sin pagar.',
                'precio_mensual' => 0,
                'moneda' => 'PEN',
                'max_conversaciones' => 100,
                'max_equipos' => 1,
                'max_personas_equipo' => 2,
                'max_personas' => 2,
                'max_flujos' => 1,
                'max_envios' => 1,
                'max_numeros' => 1,
                'max_plantillas' => 0,
                'max_productos' => 0,
                'max_familias' => 0,
                'max_respuestas' => 0,
                'dias_prueba' => 6,
                'incluye_agente_ia' => false,
                'incluye' => self::incluye(false),
                'modulos' => ModulosPlan::deClave('gratis'),
                'colaborador' => false,
            ];
        }

        $colaborador = (int) ($plan->colaborador ?? 0) === 1;
        $modulos = ModulosPlan::deFila([
            'clave' => $plan->clave,
            'modulos' => $plan->modulos ?? null,
            'incluye_agente_ia' => $plan->incluye_agente_ia,
            'colaborador' => $colaborador ? 1 : 0,
        ]);
        $ia = $modulos['ia'];

        $datos = [
            'id' => (int) $plan->id,
            'clave' => (string) $plan->clave,
            'nombre' => (string) $plan->nombre,
            'descripcion' => (string) ($plan->descripcion ?? ''),
            'precio_mensual' => (float) $plan->precio_mensual,
            'moneda' => (string) ($plan->moneda ?: 'PEN'),
            'max_conversaciones' => (int) $plan->max_conversaciones,
            'max_equipos' => (int) $plan->max_equipos,
            'max_personas_equipo' => (int) $plan->max_personas_equipo,
            'max_personas' => (int) $plan->max_personas,
            'max_flujos' => (int) $plan->max_flujos,
            'max_envios' => (int) $plan->max_envios,
            'max_numeros' => (int) $plan->max_numeros,
            'max_plantillas' => (int) ($plan->max_plantillas ?? 0),
            'max_productos' => (int) ($plan->max_productos ?? 0),
            'max_familias' => (int) ($plan->max_familias ?? 0),
            'max_respuestas' => (int) ($plan->max_respuestas ?? 0),
            'dias_prueba' => (int) ($plan->dias_prueba ?? 6),
            'incluye_agente_ia' => $ia,
            'incluye' => self::lineas($plan->incluye ?? null, $ia),
            'modulos' => $modulos,
            'colaborador' => $colaborador,
        ];

        return $colaborador ? self::sinLimites($datos) : $datos;
    }

    /** Colaborador: todo incluido, sin topes, sin prueba y sin cobro, aunque alguien edite la fila. @param array<string, mixed> $plan */
    public static function sinLimites(array $plan): array
    {
        foreach (array_keys($plan) as $campo) {
            if (str_starts_with($campo, 'max_')) {
                $plan[$campo] = 0;
            }
        }

        return array_merge($plan, ['precio_mensual' => 0.0, 'dias_prueba' => 0, 'incluye_agente_ia' => true, 'modulos' => ModulosPlan::todos()]);
    }

    /** @return list<string> */
    public static function incluye(bool $ia): array
    {
        $lista = [
            'Tienda con banners, carrito y QR',
            'Todo el equipo en la misma bandeja de WhatsApp',
            'Citas y recordatorios para no perder clientes',
            'Flujos que responden cuando tú no estás',
            'Clientes ordenados, sin chats perdidos',
        ];
        if ($ia) {
            $lista[] = 'Asistente IA';
        }

        return $lista;
    }

    /**
     * Lo que escribió el dueño, una línea por cosa. Si está vacío, la lista de siempre.
     *
     * @return list<string>
     */
    public static function lineas(mixed $texto, bool $ia): array
    {
        $guardado = self::texto($texto);
        if ($guardado === '') {
            return self::incluye($ia);
        }

        return explode("\n", $guardado);
    }

    public static function texto(mixed $valor): string
    {
        $lineas = is_array($valor) ? $valor : (preg_split('/\r\n|\r|\n/', (string) $valor) ?: []);
        $limpias = [];
        foreach ($lineas as $linea) {
            $linea = trim((string) $linea);
            if ($linea !== '') {
                $limpias[] = $linea;
            }
        }

        return implode("\n", $limpias);
    }

    /** @return array<string, int> */
    private function usoVacio(): array
    {
        return [
            'conversaciones' => 0,
            'equipos' => 0,
            'personas' => 0,
            'flujos' => 0,
            'envios' => 0,
            'numeros' => 0,
            'plantillas' => 0,
            'productos' => 0,
            'familias' => 0,
            'respuestas' => 0,
        ];
    }
}
