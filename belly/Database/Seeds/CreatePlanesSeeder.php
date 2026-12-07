<?php

namespace Belly\Database\Seeds;

use Belly\Services\ModulosPlan;
use CodeIgniter\Database\Seeder;

/**
 * Planes de Belly. Se puede repetir: crea los que falten y, a los que existen sin módulos guardados,
 * les escribe los de su clave. Nunca cambia precios, topes ni textos de un plan que ya existe.
 *
 * Escalera de módulos (cada plan trae todo lo del anterior):
 *   Prueba   → catálogo, citas, recordatorios
 *   Negocio  → + lista negra, app del asesor
 *   Equipo   → + reparto, supervisión, envíos masivos, dashboard, asistente IA
 *   Escala   → lo mismo que Equipo, con más cupo
 *   Colaborador → todo, sin topes ni cobro (no se ofrece: lo asigna el dueño)
 * El asistente IA siempre trae el reparto (ModulosPlan::REQUIERE).
 *
 * php spark db:seed "Belly\Database\Seeds\CreatePlanesSeeder"
 */
class CreatePlanesSeeder extends Seeder
{
    public function run()
    {
        if (! $this->db->tableExists('plan')) {
            return;
        }

        $ahora = date('Y-m-d H:i:s');
        $columnas = array_flip($this->db->getFieldNames('plan'));
        foreach ([...self::planes(), self::colaborador()] as $plan) {
            $existe = $this->db->table('plan')->where('clave', $plan['clave'])->get()->getRowArray();
            if ($existe === null) {
                $this->db->table('plan')->insert(array_intersect_key($plan, $columnas) + ['created_at' => $ahora]);

                continue;
            }
            if (isset($columnas['modulos']) && trim((string) ($existe['modulos'] ?? '')) === '') {
                $this->db->table('plan')->where('id', $existe['id'])->update(['modulos' => $plan['modulos']]);
            }
        }
    }

    /** @return array<string, mixed> */
    public static function colaborador(): array
    {
        return [
            'clave' => 'colaborador',
            'nombre' => 'Colaborador',
            'descripcion' => 'Para socios y aliados de Belly: todo incluido, sin límites y sin cobro.',
            'precio_mensual' => 0,
            'moneda' => 'PEN',
            'max_conversaciones' => 0,
            'max_equipos' => 0,
            'max_personas_equipo' => 0,
            'max_personas' => 0,
            'max_flujos' => 0,
            'max_envios' => 0,
            'max_numeros' => 0,
            'max_plantillas' => 0,
            'max_productos' => 0,
            'max_familias' => 0,
            'max_respuestas' => 0,
            'dias_prueba' => 0,
            'incluye_agente_ia' => 1,
            'modulos' => json_encode(ModulosPlan::todos()),
            'colaborador' => 1,
            'incluye' => "Todo lo que ofrece Belly, sin límites\nAsistente IA con reparto automático de chats\nSupervisión, envíos masivos y dashboard\nCatálogo, citas, recordatorios y app del asesor\nNúmeros, personas, chats y flujos sin tope\nSin cobro mensual",
            'activo' => 1,
            'orden' => 99,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function planes(): array
    {
        $modulos = static fn (string $clave): string => json_encode(ModulosPlan::deClave($clave));

        return [
            [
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
                'max_envios' => 0,
                'max_numeros' => 1,
                'max_plantillas' => 3,
                'max_productos' => 20,
                'max_familias' => 3,
                'max_respuestas' => 10,
                'dias_prueba' => 0,
                'incluye_agente_ia' => 0,
                'modulos' => $modulos('gratis'),
                'colaborador' => 0,
                'incluye' => "WhatsApp en una sola bandeja\nMi Catálogo con QR para compartir\nCitas y recordatorios\n1 flujo automático\nRespuestas rápidas\n2 personas y 100 chats al mes",
                'activo' => 0,
                'orden' => 1,
            ],
            [
                'clave' => 'base',
                'nombre' => 'Negocio',
                'descripcion' => 'El plan de quien ya vende y responde todos los días.',
                'precio_mensual' => 149,
                'moneda' => 'PEN',
                'max_conversaciones' => 2000,
                'max_equipos' => 1,
                'max_personas_equipo' => 5,
                'max_personas' => 5,
                'max_flujos' => 8,
                'max_envios' => 0,
                'max_numeros' => 1,
                'max_plantillas' => 15,
                'max_productos' => 300,
                'max_familias' => 20,
                'max_respuestas' => 50,
                'dias_prueba' => 6,
                'incluye_agente_ia' => 0,
                'modulos' => $modulos('base'),
                'colaborador' => 0,
                'incluye' => "Mi Catálogo: tienda con banners, carrito y QR\nProductos y servicios con fotos y stock\nTodo el equipo en la misma bandeja de WhatsApp\nCitas y recordatorios para no perder clientes\nClientes con etapas, etiquetas e importación desde Excel\n8 flujos que responden cuando tú no estás\nRespuestas rápidas y lista negra\nApp del asesor para atender desde el celular\n5 personas y 2.000 chats al mes",
                'activo' => 1,
                'orden' => 2,
            ],
            [
                'clave' => 'pro',
                'nombre' => 'Equipo',
                'descripcion' => 'Varios asesores, dos números y un asistente que no se cansa.',
                'precio_mensual' => 279,
                'moneda' => 'PEN',
                'max_conversaciones' => 8000,
                'max_equipos' => 4,
                'max_personas_equipo' => 8,
                'max_personas' => 15,
                'max_flujos' => 30,
                'max_envios' => 15,
                'max_numeros' => 2,
                'max_plantillas' => 50,
                'max_productos' => 2000,
                'max_familias' => 80,
                'max_respuestas' => 200,
                'dias_prueba' => 6,
                'incluye_agente_ia' => 1,
                'modulos' => $modulos('pro'),
                'colaborador' => 0,
                'incluye' => "Todo lo de Negocio, con más cupo\nAsistente IA que atiende y pasa el chat a una persona\nReparto automático de chats entre asesores\nSupervisión de los chats de todo el equipo\nEnvíos masivos con plantillas\n2 números de WhatsApp\n15 personas en 4 equipos y 8.000 chats al mes\nDashboard del negocio\nWebhooks para conectar tus otras herramientas",
                'activo' => 1,
                'orden' => 3,
            ],
            [
                'clave' => 'empresa',
                'nombre' => 'Escala',
                'descripcion' => 'Varias sedes, un solo lugar para atender y vender.',
                'precio_mensual' => 549,
                'moneda' => 'PEN',
                'max_conversaciones' => 25000,
                'max_equipos' => 0,
                'max_personas_equipo' => 0,
                'max_personas' => 40,
                'max_flujos' => 0,
                'max_envios' => 0,
                'max_numeros' => 5,
                'max_plantillas' => 0,
                'max_productos' => 0,
                'max_familias' => 0,
                'max_respuestas' => 0,
                'dias_prueba' => 6,
                'incluye_agente_ia' => 1,
                'modulos' => $modulos('empresa'),
                'colaborador' => 0,
                'incluye' => "Todo lo de Equipo, para varias sedes\n5 números de WhatsApp\nIA también dentro de los flujos\nEquipos, flujos, envíos y catálogo sin tope\n40 personas y 25.000 chats al mes\nAcompañamiento para dejarlo andando",
                'activo' => 1,
                'orden' => 4,
            ],
        ];
    }
}
