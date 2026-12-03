<?php

namespace Belly\Configuracion\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Días de prueba en un plan pago; se deja de ofrecer el plan gratis. */
class AddPruebaEmpresa extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('empresa') && ! $this->db->fieldExists('prueba_hasta', 'empresa')) {
            $this->forge->addColumn('empresa', [
                'prueba_hasta' => [
                    'type' => 'DATETIME',
                    'null' => true,
                    'after' => 'id_plan',
                ],
            ]);
        }

        if (! $this->db->tableExists('plan')) {
            return;
        }
        $this->db->table('plan')->where('clave', 'gratis')->update(['activo' => 0]);

        $gratis = $this->db->table('plan')->select('id')->where('clave', 'gratis')->get()->getRowArray();
        $negocio = $this->db->table('plan')->select('id')->where('clave', 'base')->where('deleted_at', null)->get()->getRowArray();
        if ($gratis && $negocio) {
            $this->db->table('empresa')
                ->groupStart()->where('id_plan', (int) $gratis['id'])->orWhere('id_plan', null)->groupEnd()
                ->where('deleted_at', null)
                ->update([
                    'id_plan' => (int) $negocio['id'],
                    'plan' => 'base',
                    'prueba_hasta' => date('Y-m-d H:i:s', strtotime('+6 days')),
                ]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('empresa') && $this->db->fieldExists('prueba_hasta', 'empresa')) {
            $this->forge->dropColumn('empresa', 'prueba_hasta');
        }
        if ($this->db->tableExists('plan')) {
            $this->db->table('plan')->where('clave', 'gratis')->update(['activo' => 1]);
        }
    }
}
