<?php

namespace Belly\Commands;

use Belly\Flujos\UseCases\RegistroFlujoUseCase;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Copia al historial los datos que los flujos y los asistentes ya tenían guardados. */
class ImportarRegistrosFlujo extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'flujos:importar-registros';
    protected $description = 'Inserta en el historial los datos que los flujos y los asistentes ya recogieron. No duplica si se corre otra vez.';

    public function run(array $params)
    {
        $registros = new RegistroFlujoUseCase();
        $flujos = $registros->importarSesiones();
        $asistentes = $registros->importarSesionesIa();
        CLI::write('Flujos — insertados: ' . $flujos['insertados'] . '. Ya estaban: ' . $flujos['omitidos'] . '.', 'green');
        CLI::write('Asistentes — insertados: ' . $asistentes['insertados'] . '. Ya estaban: ' . $asistentes['omitidos'] . '.', 'green');
    }
}
