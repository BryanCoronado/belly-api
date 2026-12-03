<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Adicionales que una empresa suma a su plan: un número más, más chats, más flujos… */
class CreateAdicionalTables extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('adicional')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'clave' => ['type' => 'VARCHAR', 'constraint' => 40],
                'nombre' => ['type' => 'VARCHAR', 'constraint' => 80],
                'descripcion' => ['type' => 'VARCHAR', 'constraint' => 180, 'null' => true],
                'campo' => ['type' => 'VARCHAR', 'constraint' => 40],
                'cantidad' => ['type' => 'INT', 'default' => 1],
                'precio_mensual' => ['type' => 'DECIMAL', 'constraint' => '10,2', 'default' => 0],
                'moneda' => ['type' => 'CHAR', 'constraint' => 3, 'default' => 'PEN'],
                'maximo' => ['type' => 'INT', 'default' => 0],
                'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'orden' => ['type' => 'INT', 'default' => 0],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
                'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey('clave');
            $this->forge->createTable('adicional', true);
        }

        if (! $this->db->tableExists('empresa_adicional')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'id_empresa' => ['type' => 'INT', 'unsigned' => true],
                'id_adicional' => ['type' => 'INT', 'unsigned' => true],
                'cantidad' => ['type' => 'INT', 'default' => 1],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey(['id_empresa', 'id_adicional']);
            $this->forge->createTable('empresa_adicional', true);
        }

        $ahora = date('Y-m-d H:i:s');
        foreach (self::catalogo() as $fila) {
            $existe = $this->db->table('adicional')->where('clave', $fila['clave'])->countAllResults();
            if ($existe === 0) {
                $this->db->table('adicional')->insert($fila + ['created_at' => $ahora]);
            }
        }
    }

    public function down()
    {
        $this->forge->dropTable('empresa_adicional', true);
        $this->forge->dropTable('adicional', true);
    }

    /** @return list<array<string, mixed>> */
    public static function catalogo(): array
    {
        return [
            ['clave' => 'numero', 'nombre' => 'Número de WhatsApp', 'descripcion' => 'Otra línea para ventas, soporte u otra sede.', 'campo' => 'max_numeros', 'cantidad' => 1, 'precio_mensual' => 59, 'moneda' => 'PEN', 'maximo' => 5, 'activo' => 1, 'orden' => 1],
            ['clave' => 'persona', 'nombre' => 'Persona en el equipo', 'descripcion' => 'Un asesor más, con su acceso y la app del celular.', 'campo' => 'max_personas', 'cantidad' => 1, 'precio_mensual' => 29, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 2],
            ['clave' => 'chats', 'nombre' => '1.000 chats al mes', 'descripcion' => 'Para meses de campaña o temporada alta.', 'campo' => 'max_conversaciones', 'cantidad' => 1000, 'precio_mensual' => 49, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 3],
            ['clave' => 'flujos', 'nombre' => '5 flujos automáticos', 'descripcion' => 'Más bots que responden solos.', 'campo' => 'max_flujos', 'cantidad' => 5, 'precio_mensual' => 39, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 4],
            ['clave' => 'equipo', 'nombre' => 'Equipo de atención', 'descripcion' => 'Otro grupo con su propio reparto de chats.', 'campo' => 'max_equipos', 'cantidad' => 1, 'precio_mensual' => 19, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 5],
            ['clave' => 'envios', 'nombre' => '10 envíos masivos al mes', 'descripcion' => 'Campañas con plantilla a tus clientes.', 'campo' => 'max_envios', 'cantidad' => 10, 'precio_mensual' => 29, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 6],
            ['clave' => 'ia', 'nombre' => 'Asistente IA', 'descripcion' => 'Responde con tu información y pasa el chat a una persona.', 'campo' => 'incluye_agente_ia', 'cantidad' => 1, 'precio_mensual' => 99, 'moneda' => 'PEN', 'maximo' => 1, 'activo' => 1, 'orden' => 7],
        ];
    }
}
