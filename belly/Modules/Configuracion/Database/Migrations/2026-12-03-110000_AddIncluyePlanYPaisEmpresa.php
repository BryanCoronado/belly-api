<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Texto libre de cada plan y país con el que se registró la empresa. */
class AddIncluyePlanYPaisEmpresa extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('plan') && ! $this->db->fieldExists('incluye', 'plan')) {
            $this->forge->addColumn('plan', [
                'incluye' => [
                    'type' => 'TEXT',
                    'null' => true,
                    'after' => 'incluye_agente_ia',
                ],
            ]);
        }

        if ($this->db->tableExists('empresa') && ! $this->db->fieldExists('codigo_pais', 'empresa')) {
            $this->forge->addColumn('empresa', [
                'codigo_pais' => [
                    'type' => 'VARCHAR',
                    'constraint' => 8,
                    'null' => true,
                    'after' => 'id_plan',
                ],
            ]);
        }

        if (! $this->db->tableExists('plan') || ! $this->db->fieldExists('incluye', 'plan')) {
            return;
        }

        $base = implode("\n", [
            'Mi Catálogo: tienda web, banners, carrito y QR',
            'WhatsApp en una sola bandeja',
            'Equipo, chats y clientes',
            'Flujos automáticos',
            'Citas',
            'Recordatorios',
        ]);
        $this->db->query(
            "UPDATE plan SET incluye = ? WHERE (incluye IS NULL OR incluye = '') AND incluye_agente_ia = 0",
            [$base]
        );
        $this->db->query(
            "UPDATE plan SET incluye = ? WHERE (incluye IS NULL OR incluye = '') AND incluye_agente_ia = 1",
            [$base . "\nAsistente IA"]
        );
    }

    public function down()
    {
        if ($this->db->tableExists('plan') && $this->db->fieldExists('incluye', 'plan')) {
            $this->forge->dropColumn('plan', 'incluye');
        }
        if ($this->db->tableExists('empresa') && $this->db->fieldExists('codigo_pais', 'empresa')) {
            $this->forge->dropColumn('empresa', 'codigo_pais');
        }
    }
}
