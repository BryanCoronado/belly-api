<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Precio por unidad para cada límite nuevo del plan. Solo crea los que falten. */
class AddAdicionalesDetalle extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('adicional')) {
            return;
        }

        $ahora = date('Y-m-d H:i:s');
        foreach (self::catalogo() as $fila) {
            $existe = $this->db->table('adicional')->where('clave', $fila['clave'])->countAllResults();
            if ($existe === 0) {
                $this->db->table('adicional')->insert($fila + ['created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }
    }

    public function down()
    {
        if ($this->db->tableExists('adicional')) {
            $claves = array_column(self::catalogo(), 'clave');
            $this->db->table('adicional')->whereIn('clave', $claves)->delete();
        }
    }

    /** @return list<array<string, mixed>> */
    public static function catalogo(): array
    {
        return [
            ['clave' => 'persona-grupo', 'nombre' => 'Persona más por grupo', 'descripcion' => 'Sube el tope de cada grupo de atención.', 'campo' => 'max_personas_equipo', 'cantidad' => 1, 'precio_mensual' => 9, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 8],
            ['clave' => 'plantillas', 'nombre' => '5 plantillas de Meta', 'descripcion' => 'Más plantillas aprobadas para escribir primero.', 'campo' => 'max_plantillas', 'cantidad' => 5, 'precio_mensual' => 15, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 9],
            ['clave' => 'respuestas', 'nombre' => '20 respuestas rápidas', 'descripcion' => 'Más textos listos para el chat.', 'campo' => 'max_respuestas', 'cantidad' => 20, 'precio_mensual' => 9, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 10],
            ['clave' => 'productos', 'nombre' => '50 productos', 'descripcion' => 'Más productos o servicios en el catálogo.', 'campo' => 'max_productos', 'cantidad' => 50, 'precio_mensual' => 19, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 11],
            ['clave' => 'familias', 'nombre' => '5 familias del catálogo', 'descripcion' => 'Más grupos para ordenar el catálogo.', 'campo' => 'max_familias', 'cantidad' => 5, 'precio_mensual' => 9, 'moneda' => 'PEN', 'maximo' => 0, 'activo' => 1, 'orden' => 12],
        ];
    }
}
