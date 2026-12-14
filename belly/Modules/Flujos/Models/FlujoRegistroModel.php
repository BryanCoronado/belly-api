<?php

namespace Belly\Flujos\Models;

use Belly\Configuracion\Models\FiltraPorEmpresa;
use CodeIgniter\Model;

class FlujoRegistroModel extends Model
{
    use FiltraPorEmpresa;

    protected $table = 'flujo_registro';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'id_empresa', 'id_flujo', 'id_conversacion', 'nombre_flujo', 'cliente_nombre',
        'telefono', 'origen', 'nodo', 'paso', 'campos', 'texto',
    ];
    protected bool $allowEmptyInserts = false;
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
}
