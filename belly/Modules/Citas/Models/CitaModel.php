<?php

namespace Belly\Citas\Models;

use Belly\Configuracion\Models\FiltraPorEmpresa;
use CodeIgniter\Model;

class CitaModel extends Model
{
    use FiltraPorEmpresa;

    protected $table = 'cita';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'id_empresa', 'id_cliente', 'id_conversacion', 'id_usuario', 'titulo', 'notas',
        'inicio_at', 'fin_at', 'estado', 'id_recordatorio',
    ];
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';
}
