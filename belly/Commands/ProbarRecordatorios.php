<?php

namespace Belly\Commands;

use Belly\Crm\Services\ConsultaClientes;
use Belly\Flujos\Domain\Disparador;
use Belly\Recordatorios\UseCases\RecordatorioUseCase;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DomainException;
use ReflectionClass;

/** Prueba rápida del módulo Recordatorios: tabla, servicio, validaciones y basura eliminada. */
class ProbarRecordatorios extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'recordatorios:probar';
    protected $description = 'Verifica que el módulo Recordatorios esté sano.';

    public function run(array $params)
    {
        $ok = 0;
        $fail = 0;
        $check = static function (bool $cond, string $msg) use (&$ok, &$fail): void {
            if ($cond) {
                $ok++;
                CLI::write('OK  ' . $msg, 'green');
            } else {
                $fail++;
                CLI::error('FAIL  ' . $msg);
            }
        };

        $db = db_connect();
        $check($db->tableExists('recordatorio'), 'tabla recordatorio');
        $check(
            $db->table('modulo')->where('alias', 'mod_recordatorios')->countAllResults() === 1,
            'menú mod_recordatorios'
        );

        helper('vip2system');
        $uc = recordatorios();
        $check($uc instanceof RecordatorioUseCase, 'helper recordatorios()');

        $consulta = new ConsultaClientes($db);
        $check($consulta->listaIds([3, 3, 7, 0, 'x']) === [3, 7], 'listaIds array (AND)');
        $check($consulta->listaIds('5,8,5') === [5, 8], 'listaIds CSV');

        $ref = new ReflectionClass($uc);
        $exigir = $ref->getMethod('exigirSegmento');
        $exigir->setAccessible(true);
        try {
            $exigir->invoke($uc, []);
            $check(false, 'exigirSegmento vacío debe fallar');
        } catch (DomainException $e) {
            $check(str_contains($e->getMessage(), 'etiqueta'), 'exigirSegmento exige filtro');
        }

        $parsear = $ref->getMethod('parsearCuando');
        $parsear->setAccessible(true);
        try {
            $parsear->invoke($uc, '');
            $check(false, 'parsearCuando vacío debe fallar');
        } catch (DomainException $e) {
            $check(true, 'parsearCuando vacío falla');
        }
        try {
            $parsear->invoke($uc, (new \DateTimeImmutable('+1 minute'))->format(DATE_ATOM));
            $check(false, 'parsearCuando +1 min debe fallar');
        } catch (DomainException $e) {
            $check(str_contains($e->getMessage(), 'minuto'), 'parsearCuando mínimo 5 min');
        }
        $cuando = $parsear->invoke($uc, (new \DateTimeImmutable('+2 hours'))->format(DATE_ATOM));
        $check($cuando instanceof \DateTimeImmutable, 'parsearCuando +2 h ok');

        $check(is_file(ROOTPATH . 'belly/Modules/Recordatorios/Config/Routes.php'), 'Routes.php del módulo');
        $check(! method_exists(bot_flujos(), 'programarFlujo'), 'programarFlujo eliminado del bot');
        $check(! method_exists(bot_flujos(), 'listarParaProgramar'), 'listarParaProgramar eliminado');
        $check(! (new ReflectionClass(Disparador::class))->hasConstant('AGENDA'), 'Disparador::AGENDA eliminado');

        $basura = $db->table('flujo_sesion')
            ->like('variables', '"_agenda"')
            ->whereIn('estado', ['esperando', 'activa'])
            ->countAllResults();
        if ($basura > 0) {
            $db->table('flujo_sesion')
                ->like('variables', '"_agenda"')
                ->whereIn('estado', ['esperando', 'activa'])
                ->set(['estado' => 'terminada', 'nodo_actual' => null, 'reanudar_at' => null, 'updated_at' => date('Y-m-d H:i:s')])
                ->update();
            CLI::write("OK  limpiadas {$basura} sesiones _agenda", 'green');
            $ok++;
        } else {
            CLI::write('OK  sin sesiones _agenda huérfanas', 'green');
            $ok++;
        }

        CLI::newLine();
        CLI::write("Resultado: {$ok} ok, {$fail} fallos", $fail ? 'red' : 'green');

        return $fail > 0 ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
