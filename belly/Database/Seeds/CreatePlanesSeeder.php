<?php

namespace Belly\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * Planes de Belly. Se puede repetir: solo crea los que falten.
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
        $tieneIncluye = $this->db->fieldExists('incluye', 'plan');
        foreach ($this->planes() as $plan) {
            if (! $tieneIncluye) {
                unset($plan['incluye']);
            }
            $existe = $this->db->table('plan')->where('clave', $plan['clave'])->where('deleted_at', null)->countAllResults();
            if ($existe > 0) {
                continue;
            }
            $this->db->table('plan')->insert($plan + ['created_at' => $ahora]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function planes(): array
    {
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
                'max_envios' => 1,
                'max_numeros' => 1,
                'incluye_agente_ia' => 0,
                'incluye' => "WhatsApp en una sola bandeja\nMi Catálogo con QR para compartir\nCitas y recordatorios de prueba\n1 flujo automático\nRespuestas rápidas\n2 personas y 100 chats al mes",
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
                'max_envios' => 5,
                'max_numeros' => 1,
                'incluye_agente_ia' => 0,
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
                'incluye_agente_ia' => 1,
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
                'incluye_agente_ia' => 1,
                'incluye' => "Todo lo de Equipo, para varias sedes\n5 números de WhatsApp\nIA también dentro de los flujos\nEquipos, flujos y envíos sin tope\n40 personas y 25.000 chats al mes\nAcompañamiento para dejarlo andando",
                'activo' => 1,
                'orden' => 4,
            ],
        ];
    }
}
