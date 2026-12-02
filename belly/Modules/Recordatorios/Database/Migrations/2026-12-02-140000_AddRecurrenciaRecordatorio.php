<?php

namespace Belly\Recordatorios\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Recurrencia: una vez, todos los días o cada semana a la misma hora. */
class AddRecurrenciaRecordatorio extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('recordatorio') || $this->db->fieldExists('recurrencia', 'recordatorio')) {
            return;
        }

        $this->forge->addColumn('recordatorio', [
            'recurrencia' => [
                'type'       => 'ENUM',
                'constraint' => ['una_vez', 'diario', 'semanal'],
                'default'    => 'una_vez',
                'after'      => 'programado_at',
            ],
        ]);
    }

    public function down()
    {
        if ($this->db->tableExists('recordatorio') && $this->db->fieldExists('recurrencia', 'recordatorio')) {
            $this->forge->dropColumn('recordatorio', 'recurrencia');
        }
    }
}
