<?php

namespace Belly\AgenteIa\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Herramientas del asistente: qué datos pide para identificar lo que busca el cliente (placa, VIN, modelo, talla…),
 * una base de referencias (identificador → datos), los identificadores que no estaban en la base,
 * y en el catálogo stock, venta por mayor, códigos equivalentes y a qué aplica cada producto.
 */
class AddHerramientasAgenteIa extends Migration
{
    public function up()
    {
        $columnasAgente = [
            'herramientas' => ['type' => 'LONGTEXT', 'null' => true],
        ];
        foreach ($columnasAgente as $columna => $definicion) {
            if (! $this->db->fieldExists($columna, 'agente_ia')) {
                $this->forge->addColumn('agente_ia', [$columna => $definicion]);
            }
        }

        if (! $this->db->fieldExists('contexto', 'agente_ia_sesion')) {
            $this->forge->addColumn('agente_ia_sesion', ['contexto' => ['type' => 'LONGTEXT', 'null' => true]]);
        }

        $columnasProducto = [
            'stock' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'vende_mayor' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'precio_mayor' => ['type' => 'DECIMAL', 'constraint' => '12,2', 'null' => true],
            'mayor_desde' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'equivalentes' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'aplica_a' => ['type' => 'LONGTEXT', 'null' => true],
        ];
        foreach ($columnasProducto as $columna => $definicion) {
            if (! $this->db->fieldExists($columna, 'producto')) {
                $this->forge->addColumn('producto', [$columna => $definicion]);
            }
        }

        if (! $this->db->tableExists('ia_referencia')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'id_empresa' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'campo' => ['type' => 'VARCHAR', 'constraint' => 40],
                'valor' => ['type' => 'VARCHAR', 'constraint' => 80],
                'datos' => ['type' => 'LONGTEXT', 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'default' => new RawSql('CURRENT_TIMESTAMP')],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey(['id_empresa', 'campo', 'valor'], 'uq_ia_referencia');
            $this->forge->addForeignKey('id_empresa', 'empresa', 'id', 'CASCADE', 'CASCADE', 'fk_ia_referencia_empresa');
            $this->forge->createTable('ia_referencia');
        }

        if (! $this->db->tableExists('ia_pendiente')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'id_empresa' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'id_conversacion' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'telefono' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
                'cliente' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
                'campo' => ['type' => 'VARCHAR', 'constraint' => 40],
                'valor' => ['type' => 'VARCHAR', 'constraint' => 80],
                'datos' => ['type' => 'LONGTEXT', 'null' => true],
                'busca' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'estado' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pendiente'],
                'created_at' => ['type' => 'DATETIME', 'default' => new RawSql('CURRENT_TIMESTAMP')],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey(['id_empresa', 'estado'], false, false, 'idx_ia_pendiente_empresa');
            $this->forge->addForeignKey('id_empresa', 'empresa', 'id', 'CASCADE', 'CASCADE', 'fk_ia_pendiente_empresa');
            $this->forge->createTable('ia_pendiente');
        }
    }

    public function down()
    {
        $this->forge->dropTable('ia_pendiente', true);
        $this->forge->dropTable('ia_referencia', true);
        foreach (['stock', 'vende_mayor', 'precio_mayor', 'mayor_desde', 'equivalentes', 'aplica_a'] as $columna) {
            if ($this->db->fieldExists($columna, 'producto')) {
                $this->forge->dropColumn('producto', $columna);
            }
        }
        if ($this->db->fieldExists('contexto', 'agente_ia_sesion')) {
            $this->forge->dropColumn('agente_ia_sesion', 'contexto');
        }
        if ($this->db->fieldExists('herramientas', 'agente_ia')) {
            $this->forge->dropColumn('agente_ia', 'herramientas');
        }
    }
}
