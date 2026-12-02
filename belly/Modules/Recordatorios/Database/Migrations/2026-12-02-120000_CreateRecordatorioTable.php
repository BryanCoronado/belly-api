<?php

namespace Belly\Recordatorios\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/** Recordatorios programados por segmento CRM (etiquetas, etapa, etc.). */
class CreateRecordatorioTable extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('recordatorio')) {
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
                'id_app' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                ],
                'id_usuario' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                ],
                'nombre' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 120,
                ],
                'modo' => [
                    'type'       => 'ENUM',
                    'constraint' => ['texto', 'plantilla'],
                ],
                'mensaje' => [
                    'type' => 'TEXT',
                    'null' => true,
                ],
                'plantilla' => [
                    'type' => 'TEXT',
                    'null' => true,
                ],
                'filtros' => [
                    'type' => 'TEXT',
                    'null' => true,
                ],
                'programado_at' => [
                    'type' => 'DATETIME',
                ],
                'estado' => [
                    'type'       => 'ENUM',
                    'constraint' => ['programado', 'enviando', 'terminado', 'cancelado', 'fallido'],
                    'default'    => 'programado',
                ],
                'total' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'default'    => 0,
                ],
                'id_envio' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                ],
                'detalle' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 255,
                    'null'       => true,
                ],
                'terminado_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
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
            $this->forge->addKey(['id_empresa', 'deleted_at', 'programado_at'], false, false, 'idx_recordatorio_empresa');
            $this->forge->addKey(['estado', 'programado_at'], false, false, 'idx_recordatorio_estado');
            $this->forge->addForeignKey('id_empresa', 'empresa', 'id', 'CASCADE', 'CASCADE', 'fk_recordatorio_empresa');
            $this->forge->createTable('recordatorio');
        }

        $this->asegurarMenu();
    }

    /** Comparte el permiso de envíos masivos para no bloquear instalaciones ya en producción. */
    private function asegurarMenu(): void
    {
        if (! $this->db->tableExists('permiso') || ! $this->db->tableExists('modulo')) {
            return;
        }

        $idPermiso = (int) ($this->db->table('permiso')->select('id')->where('alias', 'mod_envios_masivos_access')->get()->getRow('id') ?? 0);
        if ($idPermiso <= 0) {
            return;
        }

        $existe = $this->db->table('modulo')->where('alias', 'mod_recordatorios')->countAllResults() > 0;
        if ($existe) {
            return;
        }

        $idGrupo = (int) ($this->db->table('modulo')->select('id_modulo_grupo')->where('alias', 'mod_envios_masivos')->get()->getRow('id_modulo_grupo') ?? 0);
        if ($idGrupo <= 0) {
            $idGrupo = 2; // Atención
        }

        $this->db->table('modulo')->insert([
            'id_permiso' => $idPermiso,
            'id_modulo_grupo' => $idGrupo,
            'parent_id' => null,
            'nombre' => 'Recordatorios',
            'alias' => 'mod_recordatorios',
            'descripcion' => 'Avisos programados por etiqueta, etapa u otros filtros',
            'activo' => 1,
            'orden' => 5,
            'url' => '/recordatorios',
            'icon' => 'clock',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function down()
    {
        if ($this->db->tableExists('modulo')) {
            $this->db->table('modulo')->where('alias', 'mod_recordatorios')->delete();
        }
        $this->forge->dropTable('recordatorio', true);
    }
}
