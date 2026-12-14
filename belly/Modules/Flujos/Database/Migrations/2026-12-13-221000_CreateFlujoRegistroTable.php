<?php

namespace Belly\Flujos\Database\Migrations;

use Belly\Flujos\UseCases\RegistroFlujoUseCase;
use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Cada vez que el cliente responde un dato o un formulario, queda una copia fija.
 * Guarda la etiqueta del campo en ese momento: si después se edita el flujo, lo ya guardado no se mueve.
 */
class CreateFlujoRegistroTable extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('flujo_registro')) {
            return;
        }

        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'id_empresa' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'id_flujo' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'id_conversacion' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'nombre_flujo' => ['type' => 'VARCHAR', 'constraint' => 120, 'default' => ''],
            'cliente_nombre' => ['type' => 'VARCHAR', 'constraint' => 120, 'default' => ''],
            'telefono' => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => ''],
            'origen' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pregunta'],
            'nodo' => ['type' => 'VARCHAR', 'constraint' => 40, 'default' => ''],
            'paso' => ['type' => 'VARCHAR', 'constraint' => 180, 'default' => ''],
            'campos' => ['type' => 'TEXT', 'null' => true],
            'texto' => ['type' => 'TEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'default' => new RawSql('CURRENT_TIMESTAMP')],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['id_empresa', 'created_at'], false, false, 'idx_flujo_registro_empresa');
        $this->forge->addKey('id_flujo', false, false, 'idx_flujo_registro_flujo');
        $this->forge->addForeignKey('id_empresa', 'empresa', 'id', 'CASCADE', 'CASCADE', 'fk_flujo_registro_empresa');
        $this->forge->addForeignKey('id_flujo', 'flujo', 'id', 'SET NULL', 'CASCADE', 'fk_flujo_registro_flujo');
        $this->forge->addForeignKey('id_conversacion', 'conversacion', 'id', 'SET NULL', 'CASCADE', 'fk_flujo_registro_conversacion');
        $this->forge->createTable('flujo_registro');
        (new RegistroFlujoUseCase())->importarSesiones();
    }

    public function down()
    {
        $this->forge->dropTable('flujo_registro', true);
    }
}
