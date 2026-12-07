<?php

namespace Belly\Configuracion\Database\Migrations;

use Belly\Database\Seeds\CreatePlanesSeeder;
use Belly\Services\ModulosPlan;
use CodeIgniter\Database\Migration;

/**
 * Cada plan guarda qué módulos incluye (antes salían de la clave) y se suma el plan Colaborador.
 * No toca precios ni topes de los planes que ya existen: solo les escribe los módulos que ya tenían.
 */
class AddModulosYColaboradorPlan extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('plan')) {
            return;
        }

        $columnas = [];
        if (! $this->db->fieldExists('modulos', 'plan')) {
            $columnas['modulos'] = ['type' => 'TEXT', 'null' => true, 'after' => 'incluye_agente_ia'];
        }
        if (! $this->db->fieldExists('colaborador', 'plan')) {
            $columnas['colaborador'] = ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'modulos'];
        }
        if ($columnas !== []) {
            $this->forge->addColumn('plan', $columnas);
        }

        $planes = $this->db->table('plan')->get()->getResultArray();
        foreach ($planes as $fila) {
            $esColaborador = (int) $fila['colaborador'] === 1 || $fila['clave'] === 'colaborador';
            $modulos = $esColaborador ? ModulosPlan::todos() : ModulosPlan::deFila($fila);
            $this->db->table('plan')->where('id', $fila['id'])->update([
                'modulos' => $fila['modulos'] ?: json_encode($modulos),
                'colaborador' => $esColaborador ? 1 : 0,
                'incluye_agente_ia' => $modulos['ia'] ? 1 : 0,
            ]);
        }

        $hay = $this->db->table('plan')->groupStart()->where('colaborador', 1)->orWhere('clave', 'colaborador')->groupEnd()->countAllResults();
        if ($hay === 0) {
            $columnasPlan = array_flip(array_column($this->db->query('SHOW COLUMNS FROM plan')->getResultArray(), 'Field'));
            $plan = CreatePlanesSeeder::colaborador();
            $this->db->table('plan')->insert(array_intersect_key($plan, $columnasPlan) + ['created_at' => date('Y-m-d H:i:s')]);
        }
    }

    public function down()
    {
        if (! $this->db->tableExists('plan')) {
            return;
        }
        foreach (['colaborador', 'modulos'] as $columna) {
            if ($this->db->fieldExists($columna, 'plan')) {
                $this->forge->dropColumn('plan', $columna);
            }
        }
    }
}
