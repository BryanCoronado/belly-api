<?php

namespace Belly\Services;

/**
 * Lo que cada plan puede usar de verdad. Los cupos (chats, personas, números)
 * los sigue midiendo CupoPlan; aquí va lo que el plan incluye o no incluye.
 *
 * Cada plan guarda sus módulos en plan.modulos (JSON). Si un plan viejo aún no los tiene,
 * se usan los de su clave. Los módulos siempre se devuelven coherentes (ver REQUIERE).
 */
class ModulosPlan
{
    /** @var array<string, string> */
    private const RUTAS = [
        'conversacion/supervision' => 'supervision',
        'empresa/app-asesor' => 'app',
        'crm/dashboard' => 'dashboard',
        'recordatorios' => 'recordatorios',
        'lista-negra' => 'lista_negra',
        'catalogo' => 'catalogo',
        'reparto' => 'reparto',
        'envios' => 'envios',
        'citas' => 'citas',
        'ia' => 'ia',
    ];

    /** @var array<string, string> */
    private const NOMBRE = [
        'catalogo' => 'el catálogo',
        'citas' => 'las citas',
        'recordatorios' => 'los recordatorios',
        'lista_negra' => 'la lista negra',
        'app' => 'la app del asesor',
        'reparto' => 'el reparto automático',
        'supervision' => 'la supervisión',
        'envios' => 'los envíos masivos',
        'dashboard' => 'el dashboard',
        'ia' => 'el asistente IA',
    ];

    /**
     * Módulos que no funcionan solos. El asistente IA atiende según el reparto (cuándo entra y a quién
     * pasa el chat), así que un plan con IA siempre trae el reparto.
     *
     * @var array<string, list<string>>
     */
    public const REQUIERE = [
        'ia' => ['reparto'],
    ];

    /** @var array<string, list<string>> */
    private const POR_CLAVE = [
        'gratis' => ['catalogo', 'citas', 'recordatorios'],
        'base' => ['catalogo', 'citas', 'recordatorios', 'lista_negra', 'app'],
    ];

    /** @var array<string, string>|null */
    private static ?array $desde = null;

    /** @return list<string> */
    public static function lista(): array
    {
        return array_keys(self::NOMBRE);
    }

    /** Módulos de siempre según la clave del plan (para planes que aún no guardan los suyos). @return array<string, bool> */
    public static function deClave(string $clave): array
    {
        $clave = strtolower(trim($clave));
        if (in_array($clave, ['pro', 'empresa', 'colaborador'], true)) {
            return self::todos();
        }

        return self::conLista(self::POR_CLAVE[$clave] ?? self::POR_CLAVE['base']);
    }

    /** @return array<string, bool> */
    public static function todos(): array
    {
        return array_fill_keys(self::lista(), true);
    }

    /**
     * Módulos guardados (JSON, lista de claves o mapa clave => bool) → mapa completo y coherente.
     *
     * @return array<string, bool>
     */
    public static function normalizar(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }
        if (! is_array($valor)) {
            return self::conLista([]);
        }
        if (array_is_list($valor)) {
            return self::coherente(self::conLista(array_map('strval', $valor)));
        }

        $modulos = [];
        foreach (self::lista() as $modulo) {
            $modulos[$modulo] = filter_var($valor[$modulo] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        return self::coherente($modulos);
    }

    /**
     * Módulos de una fila de plan: colaborador = todos; si guardó los suyos, esos; si no, los de su clave
     * más la IA según incluye_agente_ia.
     *
     * @param array<string, mixed> $fila
     * @return array<string, bool>
     */
    public static function deFila(array $fila): array
    {
        if ((int) ($fila['colaborador'] ?? 0) === 1) {
            return self::todos();
        }
        $guardados = $fila['modulos'] ?? null;
        if (is_string($guardados) && trim($guardados) !== '' || is_array($guardados)) {
            return self::normalizar($guardados);
        }

        $modulos = self::deClave((string) ($fila['clave'] ?? ''));
        $modulos['ia'] = (int) ($fila['incluye_agente_ia'] ?? 0) === 1 || $modulos['ia'];

        return self::coherente($modulos);
    }

    /** @param array<string, bool> $modulos @return array<string, bool> */
    public static function coherente(array $modulos): array
    {
        foreach (self::REQUIERE as $modulo => $necesita) {
            if (! empty($modulos[$modulo])) {
                foreach ($necesita as $otro) {
                    $modulos[$otro] = true;
                }
            }
        }

        return $modulos;
    }

    public static function permite(int $idEmpresa, string $modulo): bool
    {
        if ($idEmpresa <= 0 || ! isset(self::NOMBRE[$modulo])) {
            return false;
        }

        $plan = (new CupoPlan())->deEmpresa($idEmpresa);

        return ! empty($plan['modulos'][$modulo]);
    }

    public static function exigir(int $idEmpresa, string $modulo): void
    {
        if (! self::permite($idEmpresa, $modulo)) {
            throw new \DomainException(self::mensaje($modulo));
        }
    }

    /** Ruta después de v1/, o null si esa ruta no depende del plan. */
    public static function moduloDeRuta(string $ruta): ?string
    {
        $ruta = strtolower(trim($ruta, '/'));
        foreach (self::RUTAS as $prefijo => $modulo) {
            if ($ruta === $prefijo || str_starts_with($ruta, $prefijo . '/')) {
                return $modulo;
            }
        }

        return null;
    }

    public static function mensaje(string $modulo): string
    {
        $que = self::NOMBRE[$modulo] ?? 'esta parte';
        $plan = self::desde()[$modulo] ?? null;
        $donde = $plan !== null ? ' Está desde el plan ' . $plan . '.' : '';
        if ($modulo === 'ia') {
            $donde .= ' También puedes agregarlo en Membresía.';
        }

        return 'Tu plan no incluye ' . $que . '.' . $donde;
    }

    /**
     * Desde qué plan (el más barato que se ofrece) viene cada módulo, para decirlo en los avisos.
     *
     * @return array<string, string>
     */
    public static function desde(): array
    {
        if (self::$desde !== null) {
            return self::$desde;
        }
        $db = db_connect();
        if (! $db->tableExists('plan')) {
            return self::$desde = [];
        }

        $consulta = $db->table('plan')->where('deleted_at', null)->where('activo', 1)->orderBy('orden', 'ASC')->orderBy('precio_mensual', 'ASC');
        if ($db->fieldExists('colaborador', 'plan')) {
            $consulta->where('colaborador', 0);
        }
        $desde = [];
        foreach ($consulta->get()->getResultArray() as $fila) {
            foreach (self::deFila($fila) as $modulo => $incluye) {
                if ($incluye && ! isset($desde[$modulo])) {
                    $desde[$modulo] = (string) $fila['nombre'];
                }
            }
        }

        return self::$desde = $desde;
    }

    /** @param list<string> $incluidos @return array<string, bool> */
    private static function conLista(array $incluidos): array
    {
        $modulos = [];
        foreach (self::lista() as $modulo) {
            $modulos[$modulo] = in_array($modulo, $incluidos, true);
        }

        return $modulos;
    }
}
