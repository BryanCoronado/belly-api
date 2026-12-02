<?php

namespace Belly\Commands;

use Belly\Services\Cifrado;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Guarda un access_token de Meta cifrado con la encryption.key local.
 * Uso: php spark whatsapp:set-token 2 EAAxxxx...
 */
class SetTokenWhatsapp extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'whatsapp:set-token';
    protected $description = 'Guarda el access_token plano de Meta (cifrado) en una app.';
    protected $usage = 'whatsapp:set-token <id_app> <access_token_plano>';

    public function run(array $params)
    {
        $idApp = (int) ($params[0] ?? 0);
        $token = trim((string) ($params[1] ?? ''));
        if ($idApp <= 0 || $token === '') {
            CLI::error('Uso: php spark whatsapp:set-token <id_app> <access_token_plano>');

            return;
        }
        if (str_starts_with($token, 'enc:')) {
            CLI::error('Ese valor ya está cifrado. Pega el token plano que te da Meta (suele empezar con EAA).');

            return;
        }

        $db = db_connect();
        $fila = $db->table('app')->where('id', $idApp)->where('deleted_at', null)->get()->getRowArray();
        if ($fila === null) {
            CLI::error("No existe app {$idApp}");

            return;
        }

        $db->table('app')->where('id', $idApp)->update([
            'access_token' => Cifrado::cifrar($token),
            'estado' => 1,
            'verificado_at' => $fila['verificado_at'] ?: date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'deleted_at' => null,
        ]);

        CLI::write("Token guardado en app #{$idApp} ({$fila['nombre']}).", 'green');
        CLI::write('Prueba: php spark whatsapp:probar-plantillas ' . $idApp);
    }
}
