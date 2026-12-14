<?php

namespace Belly\AgenteIa\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/** Varias llaves de OpenAI por empresa, y color + llave elegida en cada asistente. */
class AddLlavesYColorAgenteIa extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('ia_llave')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'id_empresa' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'nombre' => ['type' => 'VARCHAR', 'constraint' => '40'],
                'api_key' => ['type' => 'TEXT'],
                'pista' => ['type' => 'VARCHAR', 'constraint' => '20'],
                'verificada_at' => ['type' => 'DATETIME', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'default' => new RawSql('CURRENT_TIMESTAMP')],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('id_empresa', false, false, 'idx_ia_llave_empresa');
            $this->forge->addForeignKey('id_empresa', 'empresa', 'id', 'CASCADE', 'CASCADE', 'fk_ia_llave_empresa');
            $this->forge->createTable('ia_llave');
        }

        if ($this->db->tableExists('ia_conexion') && $this->db->tableExists('ia_llave')) {
            $viejas = $this->db->table('ia_conexion')->get()->getResultArray();
            foreach ($viejas as $fila) {
                $ya = $this->db->table('ia_llave')->where('id_empresa', $fila['id_empresa'])->countAllResults();
                if ($ya > 0) {
                    continue;
                }
                $this->db->table('ia_llave')->insert([
                    'id_empresa' => $fila['id_empresa'],
                    'nombre' => 'Principal',
                    'api_key' => $fila['api_key'],
                    'pista' => $fila['pista'],
                    'verificada_at' => $fila['verificada_at'],
                ]);
            }
        }

        if ($this->db->tableExists('agente_ia') && ! $this->db->fieldExists('color', 'agente_ia')) {
            $this->forge->addColumn('agente_ia', [
                'color' => ['type' => 'VARCHAR', 'constraint' => '7', 'default' => '#c026d3', 'after' => 'nombre'],
            ]);
        }
        if ($this->db->tableExists('agente_ia') && ! $this->db->fieldExists('id_llave', 'agente_ia')) {
            $this->forge->addColumn('agente_ia', [
                'id_llave' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true, 'after' => 'color'],
            ]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('agente_ia') && $this->db->fieldExists('id_llave', 'agente_ia')) {
            $this->forge->dropColumn('agente_ia', 'id_llave');
        }
        if ($this->db->tableExists('agente_ia') && $this->db->fieldExists('color', 'agente_ia')) {
            $this->forge->dropColumn('agente_ia', 'color');
        }
        $this->forge->dropTable('ia_llave', true);
    }
}
