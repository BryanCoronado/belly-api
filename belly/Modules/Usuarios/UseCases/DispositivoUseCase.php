<?php

namespace Belly\Usuarios\UseCases;

use Belly\Usuarios\Entities\UsuarioDispositivoEntity;
use Belly\Usuarios\Models\UsuarioDispositivoModel;
use DomainException;

/** Registra tokens Expo Push de la app de asesores. */
class DispositivoUseCase
{
    private UsuarioDispositivoModel $dispositivos;

    public function __construct(?UsuarioDispositivoModel $dispositivos = null)
    {
        $this->dispositivos = $dispositivos ?? new UsuarioDispositivoModel();
    }

    /**
     * @param array{expo_push_token?: string, plataforma?: string, nombre?: string|null} $datos
     * @return array<string, mixed>
     */
    public function registrar(int $idUsuario, int $idEmpresa, array $datos): array
    {
        $token = trim((string) ($datos['expo_push_token'] ?? ''));
        $esPush = str_starts_with($token, 'ExponentPushToken[') || str_starts_with($token, 'ExpoPushToken[');
        $esApp = str_starts_with($token, 'belly-app-') && strlen($token) >= 16 && strlen($token) <= 80;
        // Token nativo de FCM: cadena larga y opaca (sin prefijo Expo).
        $esFcm = ! $esPush && ! $esApp && (bool) preg_match('/^[A-Za-z0-9_:\.\-]{64,4096}$/', $token);
        if ($token === '' || (! $esPush && ! $esApp && ! $esFcm)) {
            throw new DomainException('Token de notificaciones inválido.');
        }
        $this->asegurarUsuarioDeEmpresa($idUsuario, $idEmpresa);

        $plataforma = strtolower(trim((string) ($datos['plataforma'] ?? 'android')));
        if (! in_array($plataforma, ['ios', 'android'], true)) {
            throw new DomainException('Plataforma no válida.');
        }

        $nombre = trim((string) ($datos['nombre'] ?? ''));
        $nombre = $nombre !== '' ? mb_substr($nombre, 0, 120) : null;

        $existente = $this->dispositivos
            ->withDeleted()
            ->where('expo_push_token', $token)
            ->first();

        $fila = [
            'id_usuario' => $idUsuario,
            'id_empresa' => $idEmpresa,
            'expo_push_token' => $token,
            'plataforma' => $plataforma,
            'nombre' => $nombre,
            'activo' => 1,
            'deleted_at' => null,
            'visto_en' => date('Y-m-d H:i:s'),
        ];

        if ($existente instanceof UsuarioDispositivoEntity) {
            // El modelo no deja escribir deleted_at: si la fila quedó borrada, se reactiva directo.
            db_connect()->table('usuario_dispositivo')
                ->where('id', $existente->id)
                ->update($fila + ['updated_at' => date('Y-m-d H:i:s')]);
            $guardado = $this->dispositivos->find($existente->id);
        } else {
            $id = $this->dispositivos->insert($fila);
            if (! $id) {
                throw new DomainException('No se pudo registrar el dispositivo.');
            }
            $guardado = $this->dispositivos->find($id);
        }

        if (! $guardado instanceof UsuarioDispositivoEntity || (int) $guardado->activo !== 1) {
            throw new DomainException('No se pudo dejar activo el dispositivo.');
        }

        return $this->aArray($guardado);
    }

    public function desactivar(int $idUsuario, string $token): void
    {
        $token = trim($token);
        if ($token === '') {
            throw new DomainException('Falta el token del dispositivo.');
        }

        $fila = $this->dispositivos
            ->withDeleted()
            ->where('expo_push_token', $token)
            ->where('id_usuario', $idUsuario)
            ->first();

        if (! $fila instanceof UsuarioDispositivoEntity) {
            return;
        }

        // Solo se apaga: la fila queda para que el mismo celular vuelva a activarse al entrar.
        db_connect()->table('usuario_dispositivo')
            ->where('id', $fila->id)
            ->update([
                'activo' => 0,
                'id_conversacion_abierta' => null,
                'visto_en' => null,
                'deleted_at' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /** Apaga un token que FCM dio por muerto (app desinstalada o token rotado). */
    public function olvidarToken(string $token): void
    {
        $token = trim($token);
        if ($token === '' || ! db_connect()->tableExists('usuario_dispositivo')) {
            return;
        }
        $fila = $this->dispositivos->withDeleted()->where('expo_push_token', $token)->first();
        if ($fila instanceof UsuarioDispositivoEntity) {
            db_connect()->table('usuario_dispositivo')
                ->where('id', $fila->id)
                ->update([
                    'activo' => 0,
                    'id_conversacion_abierta' => null,
                    'deleted_at' => null,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        }
    }

    /** La app sigue abierta: todos sus dispositivos activos cuentan como conectados. */
    public function tocarUsuario(int $idUsuario): void
    {
        if ($idUsuario <= 0 || ! db_connect()->tableExists('usuario_dispositivo')) {
            return;
        }
        if ($this->appBloqueada($idUsuario)) {
            return;
        }

        $ahora = date('Y-m-d H:i:s');
        // Registro a medias (activo pero marcado borrado): la app está abierta, se reactiva.
        db_connect()->table('usuario_dispositivo')
            ->where('id_usuario', $idUsuario)
            ->where('activo', 1)
            ->where('deleted_at IS NOT NULL')
            ->update(['deleted_at' => null, 'visto_en' => $ahora, 'updated_at' => $ahora]);

        db_connect()->table('usuario_dispositivo')
            ->where('id_usuario', $idUsuario)
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->update(['visto_en' => $ahora]);
    }

    /** Marca el chat abierto en primer plano para no mandar push duplicado. */
    public function marcarActivo(int $idUsuario, string $token, ?int $idConversacion): void
    {
        $token = trim($token);
        if ($token === '') {
            throw new DomainException('Falta el token del dispositivo.');
        }

        $fila = $this->dispositivos
            ->withDeleted()
            ->where('expo_push_token', $token)
            ->where('id_usuario', $idUsuario)
            ->first();

        if (! $fila instanceof UsuarioDispositivoEntity) {
            throw new DomainException('Dispositivo no registrado.');
        }
        if ($this->appBloqueada($idUsuario)) {
            throw new DomainException('La app está bloqueada para este usuario.');
        }

        // Sesión válida: si el registro quedó apagado o borrado a medias, se reactiva aquí.
        db_connect()->table('usuario_dispositivo')
            ->where('id', $fila->id)
            ->where('id_usuario', $idUsuario)
            ->update([
                'activo' => 1,
                'deleted_at' => null,
                'id_conversacion_abierta' => $idConversacion && $idConversacion > 0 ? $idConversacion : null,
                'visto_en' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * Tokens activos del usuario, omitiendo el chat abierto reciente.
     *
     * @return list<string>
     */
    public function tokensParaAviso(int $idUsuario, ?int $idConversacion = null): array
    {
        if ($idUsuario <= 0) {
            return [];
        }
        // Sin la tabla (SQL pendiente en prod) no debe tumbar webhooks ni transacciones de chat.
        if (! db_connect()->tableExists('usuario_dispositivo')) {
            return [];
        }

        if ($this->appBloqueada($idUsuario)) {
            return [];
        }

        $idEmpresa = $this->empresaDeUsuario($idUsuario);
        $idEmpresaChat = $idConversacion ? $this->empresaDeConversacion($idConversacion) : 0;
        if ($idEmpresa <= 0 || ($idEmpresaChat > 0 && $idEmpresaChat !== $idEmpresa)) {
            return [];
        }

        $this->sanarRegistros($idUsuario);

        $filas = $this->dispositivos
            ->where('id_usuario', $idUsuario)
            ->where('id_empresa', $idEmpresa)
            ->where('activo', 1)
            ->findAll();

        $tokens = [];
        $limite = time() - 90;

        foreach ($filas as $fila) {
            if (! $fila instanceof UsuarioDispositivoEntity) {
                continue;
            }
            $token = trim((string) $fila->expo_push_token);
            if ($token === '' || str_starts_with($token, 'belly-app-')) {
                continue;
            }

            if ($idConversacion && (int) $fila->id_conversacion_abierta === $idConversacion) {
                $visto = $fila->visto_en;
                $ts = is_object($visto) && method_exists($visto, 'getTimestamp')
                    ? (int) $visto->getTimestamp()
                    : (is_string($visto) ? strtotime($visto) : 0);
                if ($ts >= $limite) {
                    continue;
                }
            }

            $tokens[] = $token;
        }

        return array_values(array_unique($tokens));
    }

    /** Por qué este usuario no tiene a dónde recibir el aviso. */
    public function motivoSinAviso(int $idUsuario, ?int $idConversacion = null): string
    {
        if ($idUsuario <= 0) {
            return 'usuario inválido';
        }
        if ($this->appBloqueada($idUsuario)) {
            return 'app bloqueada';
        }
        $idEmpresa = $this->empresaDeUsuario($idUsuario);
        if ($idEmpresa <= 0) {
            return 'usuario sin empresa';
        }
        if ($idConversacion) {
            $idEmpresaChat = $this->empresaDeConversacion($idConversacion);
            if ($idEmpresaChat > 0 && $idEmpresaChat !== $idEmpresa) {
                return 'el chat es de otra empresa';
            }
        }
        if (! db_connect()->tableExists('usuario_dispositivo')) {
            return 'falta la tabla de dispositivos';
        }

        $filas = $this->dispositivos->withDeleted()->where('id_usuario', $idUsuario)->findAll();
        if ($filas === []) {
            return 'sin celular registrado';
        }

        $conPush = false;
        $apagado = false;
        $chatAbierto = false;
        foreach ($filas as $fila) {
            if (! $fila instanceof UsuarioDispositivoEntity) {
                continue;
            }
            $token = trim((string) $fila->expo_push_token);
            if ($token === '' || str_starts_with($token, 'belly-app-')) {
                continue;
            }
            $conPush = true;
            if ((int) $fila->activo !== 1) {
                $apagado = true;
                continue;
            }
            if ($idConversacion && (int) $fila->id_conversacion_abierta === $idConversacion) {
                $chatAbierto = true;
            }
        }
        if (! $conPush) {
            return 'el celular no dio permiso de notificaciones';
        }
        if ($chatAbierto) {
            return 'tiene ese chat abierto en la app';
        }
        if ($apagado) {
            return 'celular apagado por cierre de sesión o token vencido';
        }

        return 'sin celular activo';
    }

    /** Desactiva todos los dispositivos del usuario (p. ej. al bloquearle la app). */
    public function desactivarTodosDeUsuario(int $idUsuario): void
    {
        if ($idUsuario <= 0) {
            return;
        }

        $filas = $this->dispositivos
            ->where('id_usuario', $idUsuario)
            ->where('activo', 1)
            ->findAll();

        foreach ($filas as $fila) {
            if (! $fila instanceof UsuarioDispositivoEntity) {
                continue;
            }
            db_connect()->table('usuario_dispositivo')
                ->where('id', $fila->id)
                ->update([
                    'activo' => 0,
                    'id_conversacion_abierta' => null,
                    'visto_en' => null,
                    'deleted_at' => null,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        }
    }

    private function asegurarUsuarioDeEmpresa(int $idUsuario, int $idEmpresa): void
    {
        if ($idUsuario <= 0 || $idEmpresa <= 0 || $this->empresaDeUsuario($idUsuario) !== $idEmpresa) {
            throw new DomainException('El usuario no pertenece a esta empresa.');
        }
        if ($this->appBloqueada($idUsuario)) {
            throw new DomainException('La app está bloqueada para este usuario.');
        }
    }

    private function empresaDeUsuario(int $idUsuario): int
    {
        $fila = db_connect()->table('usuario')
            ->select('id_empresa')
            ->where('id', $idUsuario)
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();

        return (int) ($fila['id_empresa'] ?? 0);
    }

    private function empresaDeConversacion(int $idConversacion): int
    {
        $fila = db_connect()->table('conversacion')
            ->select('id_empresa')
            ->where('id', $idConversacion)
            ->get()
            ->getRowArray();

        return (int) ($fila['id_empresa'] ?? 0);
    }

    private function appBloqueada(int $idUsuario): bool
    {
        $db = db_connect();
        if (! $db->fieldExists('app_asesor_bloqueada', 'usuario')) {
            return false;
        }
        $fila = $db->table('usuario')
            ->select('app_asesor_bloqueada')
            ->where('id', $idUsuario)
            ->get()
            ->getRowArray();

        return (int) ($fila['app_asesor_bloqueada'] ?? 0) === 1;
    }

    /** Reactiva filas que quedaron activas pero marcadas como borradas. */
    private function sanarRegistros(int $idUsuario): void
    {
        db_connect()->table('usuario_dispositivo')
            ->where('id_usuario', $idUsuario)
            ->where('activo', 1)
            ->where('deleted_at IS NOT NULL')
            ->update(['deleted_at' => null, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * Usuarios de la empresa con estado de app + dispositivos activos.
     *
     * @return list<array<string, mixed>>
     */
    public function listarAccesosEmpresa(int $idEmpresa): array
    {
        if ($idEmpresa <= 0) {
            return [];
        }

        $db = db_connect();
        $tieneDispositivos = $db->tableExists('usuario_dispositivo');
        $tieneBloqueo = $db->fieldExists('app_asesor_bloqueada', 'usuario');

        $sql = 'SELECT u.id, u.usuario, u.activo,
                       ' . ($tieneBloqueo ? 'u.app_asesor_bloqueada' : '0 AS app_asesor_bloqueada') . ',
                       up.nombres, up.apellidos, up.foto_url
                FROM usuario u
                LEFT JOIN usuario_perfil up ON up.id_usuario = u.id AND up.deleted_at IS NULL
                WHERE u.id_empresa = ?
                  AND u.es_bot = 0
                  AND u.deleted_at IS NULL
                ORDER BY up.nombres ASC, u.usuario ASC';

        $usuarios = $db->query($sql, [$idEmpresa])->getResultArray();
        if ($usuarios === []) {
            return [];
        }

        $ids = array_map(static fn ($u) => (int) $u['id'], $usuarios);
        $porUsuario = [];
        $ahora = time();
        if ($tieneDispositivos && $ids !== []) {
            $dispositivos = $this->dispositivos
                ->whereIn('id_usuario', $ids)
                ->where('id_empresa', $idEmpresa)
                ->where('activo', 1)
                ->orderBy('visto_en', 'DESC')
                ->findAll();

            foreach ($dispositivos as $fila) {
                if (! $fila instanceof UsuarioDispositivoEntity) {
                    continue;
                }
                $idU = (int) $fila->id_usuario;
                $visto = $fila->visto_en;
                $ts = is_object($visto) && method_exists($visto, 'getTimestamp')
                    ? (int) $visto->getTimestamp()
                    : (is_string($visto) && $visto !== '' ? (int) strtotime($visto) : 0);
                $porUsuario[$idU][] = [
                    'id' => (int) $fila->id,
                    'plataforma' => (string) $fila->plataforma,
                    'nombre' => $fila->nombre,
                    'visto_en' => $ts > 0 ? date('c', $ts) : null,
                    'conectado' => $ts > 0 && ($ahora - $ts) <= 300,
                ];
            }
        }

        $salida = [];
        foreach ($usuarios as $u) {
            $id = (int) $u['id'];
            $devs = $porUsuario[$id] ?? [];
            $conectado = false;
            $ultimo = null;
            foreach ($devs as $d) {
                if ($d['conectado']) {
                    $conectado = true;
                }
                if ($d['visto_en'] && ($ultimo === null || $d['visto_en'] > $ultimo)) {
                    $ultimo = $d['visto_en'];
                }
            }
            $nombres = trim((string) ($u['nombres'] ?? ''));
            $apellidos = trim((string) ($u['apellidos'] ?? ''));
            $salida[] = [
                'id' => $id,
                'usuario' => (string) $u['usuario'],
                'nombres' => $nombres,
                'apellidos' => $apellidos,
                'nombre' => trim($nombres . ' ' . $apellidos) ?: (string) $u['usuario'],
                'foto' => $u['foto_url'] ?? null,
                'activo' => (int) ($u['activo'] ?? 0) === 1,
                'app_bloqueada' => (int) ($u['app_asesor_bloqueada'] ?? 0) === 1,
                'conectado' => $conectado,
                'ultimo_visto' => $ultimo,
                'dispositivos' => $devs,
            ];
        }

        return $salida;
    }

    /** @return array<string, mixed> */
    private function aArray(?UsuarioDispositivoEntity $fila): array
    {
        if (! $fila instanceof UsuarioDispositivoEntity) {
            return [];
        }

        return [
            'id' => (int) $fila->id,
            'plataforma' => (string) $fila->plataforma,
            'nombre' => $fila->nombre,
            'activo' => (int) $fila->activo === 1,
        ];
    }
}
