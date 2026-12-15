<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Videos de YouTube que el dueño publica en la sección Tutoriales, en el orden que elija. */
class CreateTutorialTable extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('tutorial')) {
            return;
        }

        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'titulo' => ['type' => 'VARCHAR', 'constraint' => 150],
            'descripcion' => ['type' => 'VARCHAR', 'constraint' => 500, 'default' => ''],
            'youtube_id' => ['type' => 'VARCHAR', 'constraint' => 20],
            'orden' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['activo', 'orden'], false, false, 'idx_tutorial_orden');
        $this->forge->createTable('tutorial');

        $ahora = date('Y-m-d H:i:s');
        $this->db->table('tutorial')->insert([
            'titulo' => 'Primeros pasos con Belly',
            'descripcion' => 'Recorrido inicial para configurar tu CRM y empezar a atender por WhatsApp.',
            'youtube_id' => 'IXl-Jm3-u40',
            'orden' => 1,
            'activo' => 1,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);
    }

    public function down()
    {
        $this->forge->dropTable('tutorial', true);
    }
}
