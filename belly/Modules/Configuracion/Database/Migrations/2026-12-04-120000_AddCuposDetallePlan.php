<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddCuposDetallePlan extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('plan')) {
            return;
        }

        $columnas = [];
        if (! $this->db->fieldExists('dias_prueba', 'plan')) {
            $columnas['dias_prueba'] = ['type' => 'INT', 'constraint' => 11, 'default' => 6, 'after' => 'incluye_agente_ia'];
        }
        if (! $this->db->fieldExists('max_plantillas', 'plan')) {
            $columnas['max_plantillas'] = ['type' => 'INT', 'constraint' => 11, 'default' => 0];
        }
        if (! $this->db->fieldExists('max_productos', 'plan')) {
            $columnas['max_productos'] = ['type' => 'INT', 'constraint' => 11, 'default' => 0];
        }
        if (! $this->db->fieldExists('max_familias', 'plan')) {
            $columnas['max_familias'] = ['type' => 'INT', 'constraint' => 11, 'default' => 0];
        }
        if (! $this->db->fieldExists('max_respuestas', 'plan')) {
            $columnas['max_respuestas'] = ['type' => 'INT', 'constraint' => 11, 'default' => 0];
        }
        if ($columnas !== []) {
            $this->forge->addColumn('plan', $columnas);
        }
    }

    public function down()
    {
        foreach (['dias_prueba', 'max_plantillas', 'max_productos', 'max_familias', 'max_respuestas'] as $columna) {
            if ($this->db->tableExists('plan') && $this->db->fieldExists($columna, 'plan')) {
                $this->forge->dropColumn('plan', $columna);
            }
        }
    }
}
