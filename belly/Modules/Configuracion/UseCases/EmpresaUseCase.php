<?php

namespace Belly\Configuracion\UseCases;

use Belly\Configuracion\Config\ConfiguracionConfig;
use Belly\Configuracion\Entities\EmpresaEntity;
use Belly\Configuracion\Entities\PortafolioEntity;
use Belly\Configuracion\Models\EmpresaModel;
use Belly\Configuracion\Models\PortafolioModel;
use Belly\Services\Autorizacion;

class EmpresaUseCase
{
    private const PLAN_PRUEBA = 'base';

    protected ConfiguracionConfig $config;

    public function __construct(ConfiguracionConfig $config)
    {
        $this->config = $config;
    }

    public function buscarActivaPorSlug(string $slug): ?EmpresaEntity
    {
        $slug = $this->normalizarSlug($slug);
        if ($slug === '') {
            return null;
        }

        $empresa = $this->modelo()->where('slug', $slug)->where('estado', 1)->first();

        return $empresa instanceof EmpresaEntity ? $empresa : null;
    }

    public function buscarActivaPorId(int $id): ?EmpresaEntity
    {
        if ($id <= 0) {
            return null;
        }

        $empresa = $this->modelo()->where('id', $id)->where('estado', 1)->first();

        return $empresa instanceof EmpresaEntity ? $empresa : null;
    }

    public function buscarPorId(int $id): ?EmpresaEntity
    {
        if ($id <= 0) {
            return null;
        }

        $empresa = $this->modelo()->find($id);

        return $empresa instanceof EmpresaEntity ? $empresa : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function listar(): array
    {
        $this->exigirOperador();

        $filas = $this->modelo()->orderBy('created_at', 'DESC')->findAll();
        $ids = array_map(static fn (EmpresaEntity $empresa) => (int) $empresa->id, $filas);
        $extras = $this->extrasOperador($ids);
        $campos = array_flip(db_connect()->getFieldNames('empresa'));

        $salida = [];
        foreach ($filas as $empresa) {
            $id = (int) $empresa->id;
            if (Autorizacion::esEmpresaDueño($id)) {
                continue;
            }
            $admin = $extras['admins'][$id] ?? ['nombre' => '', 'correo' => '', 'celular' => '', 'usuario' => ''];
            $salida[] = [
                ...$this->presentar($empresa),
                ...$this->fichaOperador($empresa, $campos),
                'propia' => false,
                'creada' => $empresa->created_at ? (string) $empresa->created_at : null,
                'personas' => $extras['personas'][$id] ?? 0,
                'whatsapp' => $extras['whatsapp'][$id] ?? false,
                'whatsapp_numeros' => $extras['numeros'][$id] ?? [],
                'admin_nombre' => $admin['nombre'],
                'admin_correo' => $admin['correo'],
                'admin_celular' => $admin['celular'],
                'admin_usuario' => $admin['usuario'],
            ];
        }

        return $salida;
    }

    /** @param array<string, mixed> $datos */
    public function cambiarEstado(int $id, array $datos): array
    {
        $this->exigirOperador();

        $empresa = $this->modelo()->find($id);
        if (! $empresa instanceof EmpresaEntity) {
            throw new \Exception('No encontramos esa empresa.');
        }
        if (Autorizacion::esEmpresaDueño($id)) {
            throw new \Exception('El dueño no es una empresa del CRM.');
        }

        $activa = filter_var($datos['activa'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->modelo()->update($id, ['estado' => $activa ? 1 : 0]);

        if (! $activa) {
            $this->expulsarSesionesDe($id);
        }

        return ['id' => $id, 'estado' => $activa ? 1 : 0];
    }

    /** El dueño pone una contraseña nueva al admin, sin pedir la actual. Cierra las sesiones abiertas. */
    public function cambiarClave(int $id, array $datos): array
    {
        $this->exigirOperador();
        if (Autorizacion::esEmpresaDueño($id)) {
            throw new \Exception('El dueño no es una empresa del CRM.');
        }
        if ($this->modelo()->find($id) === null) {
            throw new \Exception('No encontramos esa empresa.');
        }

        $nueva = (string) ($datos['password'] ?? '');
        if (strlen($nueva) < 8) {
            throw new \Exception('La contraseña necesita al menos 8 caracteres.');
        }
        if (! preg_match('/[A-Za-zÁÉÍÓÚáéíóúÑñ]/u', $nueva) || ! preg_match('/\d/', $nueva)) {
            throw new \Exception('La contraseña debe tener letras y números.');
        }

        $admin = db_connect()->table('usuario')
            ->select('id')
            ->where('id_empresa', $id)
            ->where('sudo', 1)
            ->where('deleted_at', null)
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();
        if ($admin === null) {
            throw new \Exception('Esa cuenta no tiene administrador.');
        }

        $idUsuario = (int) $admin['id'];
        $db = db_connect();
        $db->table('usuario')->where('id', $idUsuario)->where('id_empresa', $id)->where('deleted_at', null)->update([
            'password' => password_hash($nueva, PASSWORD_BCRYPT),
            'cuenta_bloqueada' => 0,
            'login_fallidos' => 0,
            'fecha_bloqueo' => null,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        if ($db->affectedRows() < 1) {
            throw new \Exception('No se pudo guardar la contraseña.');
        }
        helper('vip2system');
        auth()->cerrarSesionesUsuario($idUsuario);

        return ['id' => $id, 'id_usuario' => $idUsuario];
    }

    /** El dueño entra al CRM como el admin de esa empresa, sin su contraseña. */
    public function entrarComo(int $id): array
    {
        $this->exigirOperador();
        if (Autorizacion::esEmpresaDueño($id)) {
            throw new \Exception('El dueño no es una empresa del CRM.');
        }
        $empresa = $this->modelo()->find($id);
        if (! $empresa instanceof EmpresaEntity) {
            throw new \Exception('No encontramos esa empresa.');
        }

        $admin = db_connect()->table('usuario')
            ->select('id')
            ->where('id_empresa', $id)
            ->where('sudo', 1)
            ->where('deleted_at', null)
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();
        if ($admin === null) {
            throw new \Exception('Esa cuenta no tiene administrador.');
        }

        $idUsuario = (int) $admin['id'];
        $db = db_connect();
        $db->table('usuario')->where('id', $idUsuario)->update([
            'cuenta_bloqueada' => 0,
            'login_fallidos' => 0,
            'fecha_bloqueo' => null,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $supervisor = auth()->getUsuario();
        if ($supervisor === null) {
            throw new \Exception('No autenticado.');
        }
        $token = auth()->generarTokenImpersonacion($idUsuario, (int) $supervisor->id);

        $perfil = $db->table('usuario u')
            ->select('u.id, u.id_empresa, u.usuario, u.sudo, p.nombres, p.apellidos, p.foto_url')
            ->join('usuario_perfil p', 'p.id_usuario = u.id', 'left')
            ->where('u.id', $idUsuario)
            ->get()
            ->getRowArray() ?? [];

        return [
            'token' => $token,
            'usuario' => [
                'id' => $idUsuario,
                'id_empresa' => $id,
                'empresa' => (string) $empresa->slug,
                'empresa_nombre' => (string) $empresa->nombre,
                'usuario' => (string) ($perfil['usuario'] ?? ''),
                'nombres' => (string) ($perfil['nombres'] ?? ''),
                'apellidos' => (string) ($perfil['apellidos'] ?? ''),
                'foto' => $perfil['foto_url'] ?? null,
                'sudo' => 1,
                'operador' => false,
                'impersonando' => true,
                'modo_ahorro' => $this->modoAhorro($id),
                'cuenta' => (new \Belly\Services\EstadoCuenta())->deEmpresa($id),
            ],
        ];
    }

    private function expulsarSesionesDe(int $idEmpresa): void
    {
        $ids = array_map(
            static fn (array $fila): int => (int) $fila['id'],
            db_connect()->table('usuario')->select('id')->where('id_empresa', $idEmpresa)->where('deleted_at', null)->get()->getResultArray()
        );
        if ($ids === []) {
            return;
        }

        $ahora = date('Y-m-d H:i:s');
        db_connect()->table('usuario_login')->whereIn('id_usuario', $ids)->where('deleted_at', null)->update([
            'deleted_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        helper('socket');
        \SocketHelper::expulsarEmpresa($idEmpresa);
    }

    /** @param array<string, mixed> $datos */
    public function registrar(array $datos): array
    {
        $elegido = $this->exigirPlanActivo($datos);
        $datos['plan'] = $elegido['clave'];
        $datos['id_plan'] = $elegido['id'];
        $datos['prueba_hasta'] = \Belly\Services\EstadoCuenta::finPrueba($elegido['clave']);

        return $this->guardarEmpresa($datos);
    }

    /** @param array<string, mixed> $datos */
    public function crear(array $datos): array
    {
        $this->exigirOperador();

        return $this->guardarEmpresa($datos);
    }

    /** @param array<string, mixed> $datos */
    private function guardarEmpresa(array $datos): array
    {
        $nombre = trim((string) ($datos['nombre'] ?? ''));
        $slugPedido = trim((string) ($datos['slug'] ?? ''));
        $slug = $this->slugDisponible($slugPedido !== '' ? $slugPedido : $nombre);
        $elegido = $this->resolverPlan($datos);
        $plan = $elegido['clave'];
        $idPlan = $elegido['id'];
        $admin = $datos['admin'] ?? null;

        if ($nombre === '' || $slug === '') {
            throw new \Exception('El nombre de la empresa es obligatorio.');
        }
        if (mb_strlen($nombre) > 120 || mb_strlen($slug) > 80) {
            throw new \Exception('El nombre de la empresa supera el tamaño permitido.');
        }
        if (! is_array($admin)) {
            throw new \Exception('El administrador de la empresa es obligatorio.');
        }
        $db = db_connect();
        $db->transStart();

        try {
            $empresa = new EmpresaEntity();
            $empresa->nombre = $nombre;
            $empresa->slug = $slug;
            $empresa->plan = $plan;
            $empresa->id_plan = $idPlan;
            $finPrueba = ! empty($datos['prueba_hasta']) ? (string) $datos['prueba_hasta'] : \Belly\Services\EstadoCuenta::finPrueba($plan);
            if ($db->fieldExists('prueba_hasta', 'empresa')) {
                $empresa->prueba_hasta = $finPrueba;
            }
            $empresa->estado = 1;
            $codigoPais = preg_replace('/\D/', '', (string) ($datos['codigo_pais'] ?? '')) ?? '';
            if ($codigoPais !== '' && $db->fieldExists('codigo_pais', 'empresa')) {
                $empresa->codigo_pais = $codigoPais;
            }
            $this->aplicarIdentidad($empresa, $datos['identidad'] ?? null);

            $modelo = $this->modelo();
            if (! $modelo->save($empresa)) {
                throw new \Exception(json_encode($modelo->errors()));
            }

            $idEmpresa = (int) $modelo->insertID;
            $this->crearPortafolioInicial($idEmpresa);
            $administrador = usuario()->crearAdministradorEmpresa($idEmpresa, $admin);
            helper('vip2system');
            $roles = acceso()->crearRolesIniciales($idEmpresa);
            acceso()->asignarUsuarioARol((int) $administrador['id_usuario'], $roles['admin'], $idEmpresa);
            (new SuscripcionUseCase())->iniciar($idEmpresa, $idPlan ?: null, $finPrueba);

            $db->transComplete();
            if ($db->transStatus() === false) {
                throw new \Exception('No se pudo crear la empresa.');
            }

            return [
                'id' => $idEmpresa,
                'nombre' => $nombre,
                'slug' => $slug,
                'plan' => $plan,
                'estado' => 1,
                'admin' => $administrador,
            ];
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
    }

    /** @param array<string, mixed>|null $identidad */
    private function aplicarIdentidad(EmpresaEntity $empresa, ?array $identidad): void
    {
        if ($identidad === null || ! db_connect()->fieldExists('numero_doc', 'empresa')) {
            return;
        }

        $empresa->tipo_doc = (string) ($identidad['tipo'] ?? '');
        $empresa->numero_doc = (string) ($identidad['numero'] ?? '');
        $empresa->razon_social = (string) ($identidad['nombre'] ?? '');
        $empresa->estado_sunat = (string) ($identidad['estado'] ?? '');
        $empresa->condicion_sunat = (string) ($identidad['condicion'] ?? '');
        $empresa->direccion_fiscal = (string) ($identidad['direccion'] ?? '');
        $empresa->ubigeo = (string) ($identidad['ubigeo'] ?? '');
        $empresa->representante_nombre = (string) ($identidad['representante_nombre'] ?? '');
        $empresa->representante_cargo = (string) ($identidad['representante_cargo'] ?? '');
        $empresa->representante_documento = (string) ($identidad['representante_documento'] ?? '');
        $empresa->identidad_json = json_encode($identidad['crudo'] ?? $identidad, JSON_UNESCAPED_UNICODE);
    }

    private function crearPortafolioInicial(int $idEmpresa): void
    {
        $portafolio = new PortafolioEntity();
        $portafolio->id_empresa = $idEmpresa;
        $portafolio->nombre = 'whatsapp';
        $portafolio->business_id = 0;
        $portafolio->estado = 1;

        $modelo = new PortafolioModel();
        if (! $modelo->save($portafolio)) {
            throw new \Exception('No se pudo crear el portafolio inicial.');
        }
    }

    private function exigirOperador(): void
    {
        Autorizacion::exigirOperadorPlataforma('No autorizado para administrar empresas.');
    }

    private function presentar(EmpresaEntity $empresa): array
    {
        $cupo = (new \Belly\Services\CupoPlan())->resumen((int) $empresa->id);

        return [
            'id' => (int) $empresa->id,
            'nombre' => $empresa->nombre,
            'plan' => $empresa->plan ?: ($cupo['plan']['clave'] ?? 'gratis'),
            'id_plan' => (int) ($empresa->id_plan ?? $cupo['plan']['id'] ?? 0),
            'plan_nombre' => $cupo['plan']['nombre'] ?? 'Gratis',
            'plan_precio' => $cupo['plan']['precio_mensual'] ?? 0,
            'uso' => $cupo['uso'],
            'limites' => [
                'conversaciones' => $cupo['plan']['max_conversaciones'],
                'equipos' => $cupo['plan']['max_equipos'],
                'personas' => $cupo['plan']['max_personas'],
                'flujos' => $cupo['plan']['max_flujos'],
            ],
            'estado' => (int) $empresa->estado,
            'cuenta' => (new \Belly\Services\EstadoCuenta())->deEmpresa((int) $empresa->id),
            'modo_ahorro' => $this->estaEnAhorro($empresa),
        ];
    }

    /**
     * Plan visible que eligió al registrarse. No cae al plan por defecto.
     *
     * @param array<string, mixed> $datos
     * @return array{clave: string, id: int}
     */
    private function exigirPlanActivo(array $datos): array
    {
        $clave = strtolower(trim((string) ($datos['plan'] ?? '')));
        if ($clave === '' || ! preg_match('/^[a-z0-9-]{2,40}$/', $clave)) {
            throw new \Exception('Elige un plan para empezar.');
        }
        if (! db_connect()->tableExists('plan')) {
            throw new \Exception('Aún no hay planes para registrarse.');
        }

        $fila = db_connect()->table('plan')
            ->select('id, clave, activo')
            ->where('clave', $clave)
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();
        if ($fila === null || (int) $fila['activo'] !== 1) {
            throw new \Exception('Ese plan no está disponible.');
        }

        return ['clave' => (string) $fila['clave'], 'id' => (int) $fila['id']];
    }

    /**
     * @param array<string, mixed> $datos
     * @return array{clave: string, id: int|null}
     */
    private function resolverPlan(array $datos): array
    {
        $pedido = trim((string) ($datos['plan'] ?? ''));
        if ($pedido !== '') {
            $id = $this->idPlanPorClave($pedido);
            if ($id) {
                return ['clave' => $pedido, 'id' => $id];
            }
        }

        return $this->planInicial();
    }

    /** Plan con el que prueba una empresa nueva: Negocio, o el primer plan activo si no está.
     * @return array{clave: string, id: int|null}
     */
    private function planInicial(): array
    {
        if (! db_connect()->tableExists('plan')) {
            return ['clave' => 'gratis', 'id' => null];
        }

        $negocio = db_connect()->table('plan')->select('id, clave')->where('clave', self::PLAN_PRUEBA)
            ->where('activo', 1)->where('deleted_at', null)->get()->getRowArray();
        if ($negocio) {
            return ['clave' => (string) $negocio['clave'], 'id' => (int) $negocio['id']];
        }

        $fila = db_connect()->table('plan')
            ->select('id, clave')
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->orderBy('orden', 'ASC')
            ->orderBy('precio_mensual', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();

        if ($fila) {
            return ['clave' => (string) $fila['clave'], 'id' => (int) $fila['id']];
        }

        return ['clave' => 'gratis', 'id' => $this->idPlanPorClave('gratis')];
    }

    private function idPlanPorClave(string $clave): ?int
    {
        if ($clave === '' || ! db_connect()->tableExists('plan')) {
            return null;
        }
        $fila = db_connect()->table('plan')->select('id')->where('clave', $clave)->where('deleted_at', null)->get()->getRowArray();

        return $fila ? (int) $fila['id'] : null;
    }

    /**
     * Datos de registro que el dueño ve en la ficha: país, documento, dirección.
     *
     * @param array<string, int|string> $campos
     * @return array<string, string>
     */
    private function fichaOperador(EmpresaEntity $empresa, array $campos): array
    {
        $texto = static fn (string $campo): string => isset($campos[$campo]) ? trim((string) ($empresa->{$campo} ?? '')) : '';

        return [
            'slug' => $texto('slug'),
            'codigo_pais' => $texto('codigo_pais'),
            'correo' => $texto('correo'),
            'tipo_doc' => $texto('tipo_doc'),
            'numero_doc' => $texto('numero_doc'),
            'razon_social' => $texto('razon_social'),
            'direccion_fiscal' => $texto('direccion_fiscal'),
            'ubigeo' => $texto('ubigeo'),
            'representante_nombre' => $texto('representante_nombre'),
            'estado_sunat' => $texto('estado_sunat'),
            'condicion_sunat' => $texto('condicion_sunat'),
        ];
    }

    /**
     * @param list<int> $ids
     * @return array{personas: array<int, int>, whatsapp: array<int, bool>, numeros: array<int, list<string>>, admins: array<int, array{nombre:string, correo:string, celular:string, usuario:string}>}
     */
    private function extrasOperador(array $ids): array
    {
        $personas = [];
        $whatsapp = [];
        $numeros = [];
        $admins = [];
        if ($ids === []) {
            return ['personas' => $personas, 'whatsapp' => $whatsapp, 'numeros' => $numeros, 'admins' => $admins];
        }

        $db = db_connect();
        foreach ($db->table('usuario')->select('id_empresa, COUNT(*) as total')->whereIn('id_empresa', $ids)->where('deleted_at', null)->groupBy('id_empresa')->get()->getResultArray() as $fila) {
            $personas[(int) $fila['id_empresa']] = (int) $fila['total'];
        }

        foreach ($db->table('app')->select('id_empresa, telefono')->whereIn('id_empresa', $ids)->where('deleted_at', null)->where('phone_number_id IS NOT NULL', null, false)->where('phone_number_id !=', '')->get()->getResultArray() as $fila) {
            $id = (int) $fila['id_empresa'];
            $whatsapp[$id] = true;
            $telefono = trim((string) ($fila['telefono'] ?? ''));
            if ($telefono !== '') {
                $numeros[$id][] = $telefono;
            }
        }

        foreach ($db->table('usuario as u')
            ->select('u.id_empresa, u.usuario, p.nombres, p.apellidos, p.correo, p.celular')
            ->join('usuario_perfil as p', 'p.id_usuario = u.id', 'left')
            ->whereIn('u.id_empresa', $ids)
            ->where('u.sudo', 1)
            ->where('u.deleted_at', null)
            ->orderBy('u.id', 'ASC')
            ->get()
            ->getResultArray() as $fila) {
            $id = (int) $fila['id_empresa'];
            if (isset($admins[$id])) {
                continue;
            }
            $admins[$id] = [
                'nombre' => trim(($fila['nombres'] ?? '') . ' ' . ($fila['apellidos'] ?? '')),
                'correo' => (string) ($fila['correo'] ?? ''),
                'celular' => (string) ($fila['celular'] ?? ''),
                'usuario' => (string) ($fila['usuario'] ?? ''),
            ];
        }

        return ['personas' => $personas, 'whatsapp' => $whatsapp, 'numeros' => $numeros, 'admins' => $admins];
    }

    /** Modo de la empresa de la sesión (o la indicada). */
    public function modoAhorro(?int $idEmpresa = null): bool
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);
        if ($id <= 0) {
            return false;
        }

        $empresa = $this->modelo()->find($id);

        return $empresa instanceof EmpresaEntity && $this->estaEnAhorro($empresa);
    }

    /** @return array{modo_ahorro:bool} */
    public function leerModo(): array
    {
        return ['modo_ahorro' => $this->modoAhorro()];
    }

    /** @return array{activa:bool,conectados:int,version:string,apk_disponible:bool,apk_url:string|null,share_url:string|null,apk_tamano:int|null} */
    public function leerAppAsesor(?int $idEmpresa = null): array
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);
        $conectados = 0;
        if ($id > 0 && db_connect()->tableExists('usuario_dispositivo')) {
            $limite = date('Y-m-d H:i:s', time() - 300);
            $filas = db_connect()->table('usuario_dispositivo')
                ->select('id_usuario')
                ->where('id_empresa', $id)
                ->where('activo', 1)
                ->where('visto_en >=', $limite)
                ->groupBy('id_usuario')
                ->get()
                ->getResultArray();
            $conectados = count($filas);
        }

        return array_merge(
            ['activa' => $this->appAsesorActiva($id), 'conectados' => $conectados],
            $this->infoApkAsesor()
        );
    }

    /** Listado de asesores + quién está conectado a la app (admin). */
    public function accesosAppAsesor(): array
    {
        Autorizacion::exigirAdministradorEmpresa('Solo el administrador puede ver quién usa la app.');

        $id = (int) (id_empresa_sesion() ?? 0);
        $usuarios = (new \Belly\Usuarios\UseCases\DispositivoUseCase())->listarAccesosEmpresa($id);
        $conectados = 0;
        foreach ($usuarios as $u) {
            if (! empty($u['conectado']) && empty($u['app_bloqueada'])) {
                $conectados++;
            }
        }

        return array_merge(
            ['activa' => $this->appAsesorActiva($id), 'conectados' => $conectados, 'usuarios' => $usuarios],
            $this->infoApkAsesor()
        );
    }

    /**
     * Bloquea o habilita el acceso de un usuario a la app.
     *
     * @param array<string, mixed> $datos
     */
    public function guardarAccesoAppAsesor(int $idUsuario, array $datos): array
    {
        Autorizacion::exigirAdministradorEmpresa('Solo el administrador puede bloquear el acceso a la app.');

        $idEmpresa = (int) (id_empresa_sesion() ?? 0);
        if ($idEmpresa <= 0 || $idUsuario <= 0) {
            throw new \DomainException('Usuario no válido.');
        }
        if (! db_connect()->fieldExists('app_asesor_bloqueada', 'usuario')) {
            throw new \DomainException('Falta actualizar la base (columna app_asesor_bloqueada).');
        }

        $modelo = model('UsuarioModel');
        $usuario = $modelo->find($idUsuario);
        if (! $usuario || (int) ($usuario->id_empresa ?? 0) !== $idEmpresa) {
            throw new \DomainException('El usuario no pertenece a tu empresa.');
        }
        if ((int) ($usuario->id ?? 0) === (int) (id_usuario_sesion() ?? 0)) {
            throw new \DomainException('No puedes bloquearte a ti mismo en la app.');
        }

        $bloqueada = filter_var($datos['bloqueada'] ?? $datos['app_bloqueada'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $modelo->update($idUsuario, ['app_asesor_bloqueada' => $bloqueada ? 1 : 0]);

        if ($bloqueada) {
            (new \Belly\Usuarios\UseCases\DispositivoUseCase())->desactivarTodosDeUsuario($idUsuario);
        }

        return $this->accesosAppAsesor();
    }

    public function usuarioPuedeUsarAppAsesor(int $idUsuario, ?int $idEmpresa = null): bool
    {
        if ($idUsuario <= 0) {
            return false;
        }
        $id = (int) ($idEmpresa ?: id_empresa_sesion() ?: 0);
        if ($id > 0 && ! \Belly\Services\ModulosPlan::permite($id, 'app')) {
            return false;
        }
        if (! $this->appAsesorActiva($idEmpresa)) {
            return false;
        }
        if (! db_connect()->fieldExists('app_asesor_bloqueada', 'usuario')) {
            return true;
        }

        $usuario = model('UsuarioModel')->find($idUsuario);
        if (! $usuario) {
            return false;
        }
        if ($idEmpresa && (int) ($usuario->id_empresa ?? 0) !== (int) $idEmpresa) {
            return false;
        }

        return (int) ($usuario->app_asesor_bloqueada ?? 0) !== 1;
    }

    /** @param array<string, mixed> $datos */
    public function guardarAppAsesor(array $datos): array
    {
        Autorizacion::exigirAdministradorEmpresa('Solo el administrador puede activar o desactivar la app.');

        $id = (int) (id_empresa_sesion() ?? 0);
        if ($id <= 0) {
            throw new \DomainException('No hay empresa en la sesión.');
        }
        if (! db_connect()->fieldExists('app_asesor_activa', 'empresa')) {
            throw new \DomainException('Falta actualizar la base para la app de asesores.');
        }

        $activa = filter_var($datos['activa'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->modelo()->update($id, ['app_asesor_activa' => $activa ? 1 : 0]);

        return array_merge(['activa' => $activa], $this->infoApkAsesor());
    }

    /** Sube el APK que se descarga / comparte desde Integraciones. */
    public function subirApkAsesor($archivo): array
    {
        Autorizacion::exigirAdministradorEmpresa('Solo el administrador puede subir el APK.');

        if (! is_object($archivo) || ! method_exists($archivo, 'isValid') || ! $archivo->isValid()) {
            throw new \DomainException('No se recibió un APK válido.');
        }

        $nombre = strtolower((string) $archivo->getClientName());
        $ext = strtolower((string) $archivo->getClientExtension());
        $mime = strtolower((string) $archivo->getMimeType());
        $mimesOk = ['application/vnd.android.package-archive', 'application/java-archive', 'application/zip', 'application/octet-stream'];
        if ($ext !== 'apk' && ! str_ends_with($nombre, '.apk') && ! in_array($mime, $mimesOk, true)) {
            throw new \DomainException('El archivo debe ser un .apk.');
        }
        if ((int) $archivo->getSize() > 120 * 1024 * 1024) {
            throw new \DomainException('El APK no puede superar 120 MB.');
        }

        $dir = $this->directorioApkAsesor();
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException('No se pudo crear la carpeta del APK.');
        }

        $destino = $this->rutaApkAsesor();
        if (is_file($destino)) {
            @unlink($destino);
        }
        if (! $archivo->move($dir, 'belly-asesor.apk', true)) {
            throw new \RuntimeException('No se pudo guardar el APK.');
        }

        $version = trim((string) (service('request')->getPost('version') ?? ''));
        if ($version !== '') {
            // Solo informativo en respuesta; la versión publicada se lee del env o del nombre.
        }

        return array_merge(['activa' => $this->appAsesorActiva()], $this->infoApkAsesor());
    }

    public function rutaApkAsesor(): string
    {
        return $this->directorioApkAsesor() . 'belly-asesor.apk';
    }

    private function directorioApkAsesor(): string
    {
        return WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR;
    }

    /** @return array{version:string,apk_disponible:bool,apk_url:string|null,share_url:string|null,apk_tamano:int|null} */
    private function infoApkAsesor(): array
    {
        $version = trim((string) env('APP_ASESOR_VERSION', '1.0.0')) ?: '1.0.0';
        $ruta = $this->rutaApkAsesor();
        // Compatibilidad: también acepta el APK dejado a mano en public/app/
        $rutaPublica = FCPATH . 'app' . DIRECTORY_SEPARATOR . 'belly-asesor.apk';
        if (! is_file($ruta) && is_file($rutaPublica)) {
            $ruta = $rutaPublica;
        }
        $disponible = is_file($ruta) && is_readable($ruta) && filesize($ruta) > 0;
        // Ruta del controlador (no archivo estático): evita 404 si falta el .apk en public/
        $url = $disponible ? rtrim(site_url('v1/publico/app-asesor.apk'), '/') : null;

        return [
            'version' => $version,
            'apk_disponible' => $disponible,
            'apk_url' => $url,
            'share_url' => $url,
            'apk_tamano' => $disponible ? (int) filesize($ruta) : null,
        ];
    }

    public function appAsesorActiva(?int $idEmpresa = null): bool
    {
        $id = $idEmpresa ?? (int) (id_empresa_sesion() ?? 0);
        if ($id <= 0 || ! db_connect()->fieldExists('app_asesor_activa', 'empresa')) {
            return true;
        }

        $empresa = $this->modelo()->find($id);
        if (! $empresa instanceof EmpresaEntity) {
            return true;
        }

        return (int) ($empresa->app_asesor_activa ?? 1) === 1;
    }

    /** @param array<string, mixed> $datos */
    public function guardarModo(array $datos): array
    {
        Autorizacion::exigirAdministradorEmpresa('Solo el administrador puede cambiar el modo de la empresa.');

        $id = (int) (id_empresa_sesion() ?? 0);
        if ($id <= 0) {
            throw new \DomainException('No hay empresa en la sesión.');
        }
        if (! db_connect()->fieldExists('modo_ahorro', 'empresa')) {
            throw new \DomainException('Falta actualizar la base para el modo ahorro.');
        }

        $activo = filter_var($datos['modo_ahorro'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->modelo()->update($id, ['modo_ahorro' => $activo ? 1 : 0]);

        return ['modo_ahorro' => $activo];
    }

    private function estaEnAhorro(object $empresa): bool
    {
        if (! db_connect()->fieldExists('modo_ahorro', 'empresa')) {
            return false;
        }

        return (int) ($empresa->modo_ahorro ?? 0) === 1;
    }

    private function slugDisponible(string $origen): string
    {
        $base = $this->normalizarSlug($origen);
        if ($base === '') {
            $base = 'empresa';
        }
        $base = substr($base, 0, 70);

        $slug = $base;
        $n = 2;
        while ($this->modelo()->where('slug', $slug)->first() !== null) {
            $slug = $base . '-' . $n;
            $n++;
            if ($n > 80) {
                $slug = $base . '-' . bin2hex(random_bytes(2));
                break;
            }
        }

        return $slug;
    }

    private function normalizarSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

        return trim($slug, '-');
    }

    private function modelo(): EmpresaModel
    {
        $clase = $this->config->empresa_provider;

        return new $clase();
    }
}
