<?php

namespace Belly\Usuarios\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Los tokens de FCM pueden pasar de 255 caracteres. */
class AmpliarTokenDispositivo extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('usuario_dispositivo')) {
            return;
        }

        $this->forge->modifyColumn('usuario_dispositivo', [
            'expo_push_token' => [
                'name'       => 'expo_push_token',
                'type'       => 'VARCHAR',
                'constraint' => 512,
            ],
        ]);
    }

    public function down()
    {
        if (! $this->db->tableExists('usuario_dispositivo')) {
            return;
        }

        $this->forge->modifyColumn('usuario_dispositivo', [
            'expo_push_token' => [
                'name'       => 'expo_push_token',
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
        ]);
    }
}
