<?php

namespace Belly\Configuracion\UseCases;

use Belly\Services\Autorizacion;

/** Quién tiene el CRM abierto en el navegador en este momento. */
class PresenciaUseCase
{
    /** Segundos sin aviso: ya no se considera que está usando la web. */
    private const VENTANA = 70;

    public function registrar(string $ruta): void
    {
        $db = db_connect();
        if (! $db->tableExists('usuario_presencia')) {
            return;
        }

        helper('vip2system');
        $usuario = auth()->getUsuario();
        $idEmpresa = (int) (id_empresa_sesion() ?? 0);
        if ($usuario === null || $idEmpresa <= 0 || (int) ($usuario->es_bot ?? 0) === 1) {
            return;
        }

        $ruta = mb_substr(trim($ruta), 0, 180);
        if ($ruta === '' || ! str_starts_with($ruta, '/')) {
            $ruta = '/';
        }
        $impersonando = auth()->impersonando() ? 1 : 0;
        $ahora = date('Y-m-d H:i:s');
        $corte = date('Y-m-d H:i:s', time() - self::VENTANA);

        $db->query(
            'INSERT INTO usuario_presencia (id_usuario, id_empresa, ruta, impersonando, desde, visto_en)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                id_empresa = VALUES(id_empresa),
                ruta = VALUES(ruta),
                desde = IF(visto_en < ?, VALUES(desde), desde),
                visto_en = VALUES(visto_en)',
            [(int) $usuario->id, $idEmpresa, $ruta, $impersonando, $ahora, $ahora, $corte]
        );

        if (str_starts_with($ruta, '/app')) {
            (new \Belly\Usuarios\UseCases\DispositivoUseCase())->tocarUsuario((int) $usuario->id);
        }
    }

    /**
     * @return array{disponible:bool,usando:list<array<string,mixed>>,mirando:list<array<string,mixed>>}
     */
    public function listar(): array
    {
        Autorizacion::exigirOperadorPlataforma('Solo el dueño puede ver quién está en la web.');

        $db = db_connect();
        if (! $db->tableExists('usuario_presencia')) {
            return ['disponible' => false, 'usando' => [], 'mirando' => []];
        }

        $corte = date('Y-m-d H:i:s', time() - self::VENTANA);
        $filas = $db->table('usuario_presencia')
            ->select('usuario_presencia.id_usuario, usuario_presencia.id_empresa, usuario_presencia.ruta, usuario_presencia.impersonando, usuario_presencia.desde, usuario_presencia.visto_en, usuario.usuario, usuario.sudo, usuario_perfil.nombres, usuario_perfil.apellidos, empresa.nombre AS empresa')
            ->join('usuario', 'usuario.id = usuario_presencia.id_usuario')
            ->join('usuario_perfil', 'usuario_perfil.id_usuario = usuario.id', 'left')
            ->join('empresa', 'empresa.id = usuario_presencia.id_empresa', 'left')
            ->where('usuario_presencia.visto_en >=', $corte)
            ->where('usuario.deleted_at', null)
            ->where('usuario.es_bot', 0)
            ->orderBy('usuario_presencia.visto_en', 'DESC')
            ->get()
            ->getResultArray();

        $usando = [];
        $mirando = [];
        foreach ($filas as $fila) {
            $nombre = trim(((string) ($fila['nombres'] ?? '')) . ' ' . ((string) ($fila['apellidos'] ?? '')));
            $item = [
                'id' => (int) $fila['id_usuario'],
                'id_empresa' => (int) $fila['id_empresa'],
                'nombre' => $nombre !== '' ? $nombre : (string) $fila['usuario'],
                'usuario' => (string) $fila['usuario'],
                'empresa' => (string) ($fila['empresa'] ?? ''),
                'rol' => (int) ($fila['sudo'] ?? 0) === 1 ? 'Administrador' : 'Usuario',
                'ruta' => (string) ($fila['ruta'] ?? ''),
                'desde' => (string) $fila['desde'],
                'visto_en' => (string) $fila['visto_en'],
            ];
            if ((int) $fila['impersonando'] === 1) {
                $mirando[] = $item;
            } else {
                $usando[] = $item;
            }
        }

        return ['disponible' => true, 'usando' => $usando, 'mirando' => $mirando];
    }
}
