<?php

namespace Belly\Mensajes\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Una reacción por lado: la del cliente y la del número de la empresa. */
class CreateMensajeReaccionTable extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('mensaje_reaccion')) {
            return;
        }

        $this->forge->addField([
            'id' => [
                'type' => 'INT',
                'constraint' => 11,
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'id_mensaje' => [
                'type' => 'INT',
                'constraint' => 11,
                'unsigned' => true,
            ],
            'id_conversacion' => [
                'type' => 'INT',
                'constraint' => 11,
                'unsigned' => true,
            ],
            'emoji' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
            ],
            'de' => [
                'type' => 'VARCHAR',
                'constraint' => 10,
            ],
            'id_usuario' => [
                'type' => 'INT',
                'constraint' => 11,
                'unsigned' => true,
                'null' => true,
            ],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['id_mensaje', 'de'], 'uk_reaccion_mensaje_de');
        $this->forge->addKey('id_conversacion');
        $this->forge->createTable('mensaje_reaccion', true);
    }

    public function down()
    {
        $this->forge->dropTable('mensaje_reaccion', true);
    }
}
