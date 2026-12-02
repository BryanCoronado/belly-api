<?php

namespace Belly\Citas\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/** Citas del cliente (agenda) enlazables a un recordatorio de WhatsApp. */
class CreateCitaTable extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('cita')) {
            $this->forge->addField([
                'id' => [
                    'type'           => 'INT',
                    'constraint'     => 11,
                    'unsigned'       => true,
                    'auto_increment' => true,
                ],
                'id_empresa' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                ],
                'id_cliente' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                ],
                'id_conversacion' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                ],
                'id_usuario' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                ],
                'titulo' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 160,
                ],
                'notas' => [
                    'type' => 'TEXT',
                    'null' => true,
                ],
                'inicio_at' => [
                    'type' => 'DATETIME',
                ],
                'fin_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                ],
                'estado' => [
                    'type'       => 'ENUM',
                    'constraint' => ['programada', 'confirmada', 'cancelada', 'cumplida', 'no_asistio'],
                    'default'    => 'programada',
                ],
                'id_recordatorio' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                ],
                'created_at' => [
                    'type'    => 'DATETIME',
                    'default' => new RawSql('CURRENT_TIMESTAMP'),
                ],
                'updated_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                ],
                'deleted_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                ],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey(['id_empresa', 'deleted_at', 'inicio_at'], false, false, 'idx_cita_empresa_inicio');
            $this->forge->addKey(['id_cliente', 'deleted_at'], false, false, 'idx_cita_cliente');
            $this->forge->addKey(['id_conversacion'], false, false, 'idx_cita_conversacion');
            $this->forge->addForeignKey('id_empresa', 'empresa', 'id', 'CASCADE', 'CASCADE', 'fk_cita_empresa');
            $this->forge->createTable('cita');
        }

        if ($this->db->tableExists('recordatorio') && ! $this->db->fieldExists('id_cita', 'recordatorio')) {
            $this->forge->addColumn('recordatorio', [
                'id_cita' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                    'after'      => 'id_envio',
                ],
                'contexto' => [
                    'type'  => 'TEXT',
                    'null'  => true,
                    'after' => 'id_cita',
                ],
            ]);
            $this->db->query('ALTER TABLE recordatorio ADD INDEX idx_recordatorio_cita (id_cita)');
        }

        $this->asegurarMenu();
    }

    private function asegurarMenu(): void
    {
        if (! $this->db->tableExists('permiso') || ! $this->db->tableExists('modulo')) {
            return;
        }

        $idPermiso = (int) ($this->db->table('permiso')->select('id')->where('alias', 'mod_conversaciones_chat_access')->get()->getRow('id') ?? 0);
        if ($idPermiso <= 0) {
            return;
        }

        $existe = $this->db->table('modulo')->where('alias', 'mod_citas')->countAllResults() > 0;
        if ($existe) {
            return;
        }

        $idGrupo = (int) ($this->db->table('modulo')->select('id_modulo_grupo')->where('alias', 'mod_leads_clientes')->get()->getRow('id_modulo_grupo') ?? 0);
        if ($idGrupo <= 0) {
            $idGrupo = 2;
        }

        $this->db->table('modulo')->insert([
            'id_permiso' => $idPermiso,
            'id_modulo_grupo' => $idGrupo,
            'parent_id' => null,
            'nombre' => 'Citas',
            'alias' => 'mod_citas',
            'descripcion' => 'Agenda de citas del cliente y avisos previos',
            'activo' => 1,
            'orden' => 3,
            'url' => '/citas',
            'icon' => 'calendar',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function down()
    {
        if ($this->db->tableExists('modulo')) {
            $this->db->table('modulo')->where('alias', 'mod_citas')->delete();
        }
        if ($this->db->tableExists('recordatorio') && $this->db->fieldExists('id_cita', 'recordatorio')) {
            $this->forge->dropColumn('recordatorio', ['id_cita', 'contexto']);
        }
        $this->forge->dropTable('cita', true);
    }
}
