<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Última pantalla que tiene abierta cada persona en el CRM. Sirve para ver quién está en la web ahora. */
class CreateUsuarioPresenciaTable extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('usuario_presencia')) {
            return;
        }

        $this->forge->addField([
            'id_usuario' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'id_empresa' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'ruta' => ['type' => 'VARCHAR', 'constraint' => 180, 'default' => ''],
            'impersonando' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'desde' => ['type' => 'DATETIME'],
            'visto_en' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey(['id_usuario', 'impersonando']);
        $this->forge->addKey('visto_en', false, false, 'idx_usuario_presencia_visto');
        $this->forge->createTable('usuario_presencia');
    }

    public function down()
    {
        $this->forge->dropTable('usuario_presencia', true);
    }
}
