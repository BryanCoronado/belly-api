<?php

namespace Belly\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** Prueba rápida: descifra el token de la app y lista plantillas Meta. */
class ProbarPlantillasMeta extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'whatsapp:probar-plantillas';
    protected $description = 'Lista plantillas Meta de una app (por defecto id=1).';
    protected $usage = 'whatsapp:probar-plantillas [id_app]';

    public function run(array $params)
    {
        helper('vip2system');
        $idApp = (int) ($params[0] ?? 1);
        $app = app()->getAppProvider()->find($idApp);
        if ($app === null) {
            CLI::error("No existe app {$idApp}");

            return;
        }

        $token = (string) ($app->access_token ?? '');
        CLI::write("App #{$app->id} · {$app->nombre} · tel={$app->telefono}");
        CLI::write('WABA=' . ($app->whatsapp_business_account_id ?? '—'));
        CLI::write('Token descifrado: ' . ($token !== '' ? ('sí (' . strlen($token) . ' chars)') : 'NO'));

        if ($token === '') {
            CLI::error('No se pudo descifrar el access_token. Revisa encryption.key.');

            return;
        }

        helper('vip2system');
        try {
            $lista = crm_envios()->plantillas();
            CLI::write('Plantillas disponibles (Meta o demo local): ' . count($lista), 'green');
            foreach (array_slice($lista, 0, 20) as $p) {
                $status = $p['status'] ?? '?';
                $name = $p['name'] ?? '?';
                $lang = $p['language'] ?? '';
                CLI::write(' - [' . $status . '] ' . $name . ' (' . $lang . ') id=' . ($p['id'] ?? ''));
            }
        } catch (\Throwable $e) {
            CLI::error($e->getMessage());
        }
    }
}
