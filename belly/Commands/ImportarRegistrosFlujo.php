<?php

namespace Belly\Commands;

use Belly\Flujos\UseCases\RegistroFlujoUseCase;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Copia al historial los datos que los flujos ya tenían guardados en sus sesiones. */
class ImportarRegistrosFlujo extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'flujos:importar-registros';
    protected $description = 'Inserta en el historial los datos que los flujos ya recogieron. No duplica si se corre otra vez.';

    public function run(array $params)
    {
        $resultado = (new RegistroFlujoUseCase())->importarSesiones();
        CLI::write('Insertados: ' . $resultado['insertados'] . '. Ya estaban: ' . $resultado['omitidos'] . '.', 'green');
    }
}
