<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Una suscripción por empresa (prueba, activa, por pagar, suspendida o cancelada),
 * su historial, y el periodo que cubre cada cobro. Las filas de las empresas que ya existen
 * las crea `php spark suscripciones:procesar` (o el primer acceso de cada empresa).
 */
class CreateSuscripcion extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('suscripcion')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'id_empresa' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'id_plan' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'estado' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'prueba'],
                'prueba_inicio' => ['type' => 'DATETIME', 'null' => true],
                'prueba_fin' => ['type' => 'DATETIME', 'null' => true],
                'periodo_inicio' => ['type' => 'DATETIME', 'null' => true],
                'periodo_fin' => ['type' => 'DATETIME', 'null' => true],
                'gracia_hasta' => ['type' => 'DATETIME', 'null' => true],
                'renovar' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'suspendida_at' => ['type' => 'DATETIME', 'null' => true],
                'cancelada_at' => ['type' => 'DATETIME', 'null' => true],
                'motivo' => ['type' => 'VARCHAR', 'constraint' => 190, 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey('id_empresa');
            $this->forge->addKey('estado');
            $this->forge->createTable('suscripcion', true);
        }

        if (! $this->db->tableExists('suscripcion_evento')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'id_empresa' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'tipo' => ['type' => 'VARCHAR', 'constraint' => 40],
                'detalle' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'id_pago' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'id_usuario' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey('id_empresa');
            $this->forge->createTable('suscripcion_evento', true);
        }

        if ($this->db->tableExists('pago')) {
            $columnas = [
                'periodo_inicio' => ['type' => 'DATETIME', 'null' => true, 'after' => 'periodo'],
                'periodo_fin' => ['type' => 'DATETIME', 'null' => true, 'after' => 'periodo_inicio'],
                'tipo' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true, 'after' => 'estado'],
                'origen' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'manual', 'after' => 'tipo'],
                'referencia_externa' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true, 'after' => 'referencia'],
            ];
            foreach ($columnas as $nombre => $definicion) {
                if (! $this->db->fieldExists($nombre, 'pago')) {
                    $this->forge->addColumn('pago', [$nombre => $definicion]);
                }
            }
        }
    }

    public function down()
    {
        $this->forge->dropTable('suscripcion_evento', true);
        $this->forge->dropTable('suscripcion', true);
        if ($this->db->tableExists('pago')) {
            foreach (['periodo_inicio', 'periodo_fin', 'tipo', 'origen', 'referencia_externa'] as $nombre) {
                if ($this->db->fieldExists($nombre, 'pago')) {
                    $this->forge->dropColumn('pago', $nombre);
                }
            }
        }
    }
}
