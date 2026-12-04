<?php

namespace Belly\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Crea la suscripción de las empresas que aún no la tienen, termina pruebas, abre cobros de renovación
 * y suspende a quien pasó la fecha límite sin pagar. El servidor de tiempo real ya lo hace cada 5 minutos;
 * este comando sirve tras desplegar o desde un cron si ese servidor no corre.
 */
class ProcesarSuscripciones extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'suscripciones:procesar';
    protected $description = 'Pone al día las suscripciones: pruebas, renovaciones y suspensiones.';
    protected $usage = 'suscripciones:procesar';

    public function run(array $params)
    {
        helper('vip2system');

        $total = 0;
        $vueltas = 0;
        do {
            $hechas = (new \Belly\Configuracion\UseCases\SuscripcionUseCase())->procesarTodas();
            $total += $hechas;
        } while ($hechas > 0 && ++$vueltas < 20);

        CLI::write("Suscripciones puestas al día: {$total}");

        return EXIT_SUCCESS;
    }
}
