<?php

namespace Belly\Catalogo\UseCases;

use Belly\Catalogo\Entities\FamiliaProductoEntity;
use Belly\Catalogo\Entities\ProductoEntity;
use Belly\Catalogo\Models\FamiliaProductoModel;
use Belly\Catalogo\Models\ProductoModel;
use Belly\Services\HojaCalculo;
use DomainException;

/**
 * Carga masiva de productos y familias desde un Excel o CSV.
 *
 * - La primera fila son los títulos (Nombre, Familia, Código, Precio, Stock…). No importa el orden ni las tildes.
 * - Las familias que no existen se crean.
 * - Si el código (o, sin código, el nombre) ya existe, se actualiza; las celdas vacías no borran lo que había.
 * - «Aplica a»: columnas que empiezan con «Aplica» (Aplica marca, Aplica modelo, Aplica año…).
 *   Para varias combinaciones repite el código en otra fila o deja el nombre vacío debajo.
 */
class ImportarCatalogoUseCase
{
    public const MAX_FILAS = 3000;
    private const MAX_ERRORES = 30;

    /** Título normalizado → campo. */
    private const COLUMNAS = [
        'nombre' => 'nombre', 'producto' => 'nombre', 'nombre_del_producto' => 'nombre', 'descripcion_corta' => 'resumen',
        'tipo' => 'tipo',
        'familia' => 'familia', 'categoria' => 'familia', 'linea' => 'familia',
        'codigo' => 'codigo', 'sku' => 'codigo', 'codigo_sku' => 'codigo', 'cod' => 'codigo', 'referencia' => 'codigo',
        'marca' => 'marca',
        'precio' => 'precio', 'precio_unitario' => 'precio', 'precio_menor' => 'precio', 'precio_por_menor' => 'precio', 'pvp' => 'precio',
        'precio_oferta' => 'precio_oferta', 'oferta' => 'precio_oferta',
        'moneda' => 'moneda',
        'unidad' => 'unidad', 'unidad_de_medida' => 'unidad',
        'stock' => 'stock', 'stock_unidades' => 'stock', 'cantidad' => 'stock', 'existencias' => 'stock',
        'disponibilidad' => 'disponibilidad', 'estado' => 'disponibilidad',
        'resumen' => 'resumen',
        'descripcion' => 'descripcion', 'detalle' => 'descripcion',
        'por_mayor' => 'vende_mayor', 'vende_por_mayor' => 'vende_mayor', 'se_vende_por_mayor' => 'vende_mayor', 'mayorista' => 'vende_mayor', 'vende_mayor' => 'vende_mayor',
        'precio_mayor' => 'precio_mayor', 'precio_por_mayor' => 'precio_mayor', 'precio_mayorista' => 'precio_mayor',
        'mayor_desde' => 'mayor_desde', 'desde' => 'mayor_desde', 'mayor_desde_unidades' => 'mayor_desde', 'minimo_por_mayor' => 'mayor_desde', 'desde_unidades' => 'mayor_desde',
        'equivalentes' => 'equivalentes', 'codigos_equivalentes' => 'equivalentes', 'codigos_alternativos' => 'equivalentes', 'alternativos' => 'equivalentes',
        'imagen' => 'imagen_url', 'foto' => 'imagen_url', 'imagen_url' => 'imagen_url', 'url_imagen' => 'imagen_url', 'url_foto' => 'imagen_url',
        'activo' => 'activo',
        'visible' => 'visible_catalogo', 'visible_en_catalogo' => 'visible_catalogo', 'visible_catalogo' => 'visible_catalogo',
        'destacado' => 'destacado',
    ];

    private const BOOLEANOS = ['vende_mayor', 'activo', 'visible_catalogo', 'destacado'];

    /** Claves de «Aplica a» que no salen igual del título. */
    private const SINONIMOS_APLICA = ['ano' => 'anio', 'anos' => 'anio', 'year' => 'anio', 'modelos' => 'modelo', 'marcas' => 'marca'];

    private ProductoUseCase $productos;
    private FamiliaProductoUseCase $familias;
    private ProductoModel $modeloProductos;
    private FamiliaProductoModel $modeloFamilias;

    public function __construct(
        ?ProductoUseCase $productos = null,
        ?FamiliaProductoUseCase $familias = null,
        ?ProductoModel $modeloProductos = null,
        ?FamiliaProductoModel $modeloFamilias = null,
    ) {
        $this->productos = $productos ?? new ProductoUseCase();
        $this->familias = $familias ?? new FamiliaProductoUseCase();
        $this->modeloProductos = $modeloProductos ?? new ProductoModel();
        $this->modeloFamilias = $modeloFamilias ?? new FamiliaProductoModel();
    }

    /**
     * @param string|list<list<string>> $archivo texto CSV o la hoja ya leída
     * @return array{creados: int, actualizados: int, familias_creadas: int, omitidos: int, errores: list<string>}
     */
    public function importar(mixed $archivo, bool $actualizar = true): array
    {
        $filas = is_array($archivo) ? $archivo : HojaCalculo::desdeTexto(is_string($archivo) ? $archivo : '');
        [$columnas, $aplica] = $this->titulos(array_shift($filas) ?? []);
        if (! in_array('nombre', $columnas, true) && ! in_array('codigo', $columnas, true)) {
            throw new DomainException('La primera fila debe tener los títulos y al menos la columna «Nombre» (o «Código» para actualizar). Descarga la plantilla para ver el formato.');
        }

        $resultado = ['creados' => 0, 'actualizados' => 0, 'familias_creadas' => 0, 'omitidos' => 0, 'errores' => []];
        $items = $this->agrupar($filas, $columnas, $aplica, $resultado);

        $resumen = cupo()->resumen();
        $libresProductos = $this->libres($resumen, 'max_productos', 'productos');
        $libresFamilias = $this->libres($resumen, 'max_familias', 'familias');
        $familias = $this->familiasPorNombre();

        foreach ($items as $item) {
            try {
                $datos = $item['datos'];
                if (isset($datos['familia'])) {
                    $clave = mb_strtolower($datos['familia']);
                    if (! isset($familias[$clave])) {
                        if ($libresFamilias !== null && $libresFamilias <= 0) {
                            throw new DomainException('tu plan no admite más familias; quedó sin familia.');
                        }
                        $nueva = $this->familias->crear(['nombre' => mb_substr($datos['familia'], 0, 80)], false);
                        $familias[$clave] = (int) $nueva['id'];
                        $resultado['familias_creadas']++;
                        $libresFamilias = $libresFamilias === null ? null : $libresFamilias - 1;
                    }
                    $datos['id_familia'] = $familias[$clave];
                }
                unset($datos['familia']);
                if ($item['aplica_a'] !== []) {
                    $datos['aplica_a'] = $item['aplica_a'];
                }

                $existente = $this->existente($datos);
                if ($existente !== null) {
                    if (! $actualizar) {
                        $resultado['omitidos']++;
                        continue;
                    }
                    $this->productos->actualizar((int) $existente->id, $datos);
                    $resultado['actualizados']++;
                    continue;
                }

                if (! isset($datos['nombre'])) {
                    throw new DomainException('no hay ningún producto con ese código; ponle nombre para crearlo.');
                }
                if ($libresProductos !== null && $libresProductos <= 0) {
                    $this->error($resultado, $item['linea'], 'tu plan no admite más productos. Sube de plan para cargar el resto.');
                    break;
                }
                $this->productos->crear($datos + ['moneda' => 'PEN', 'unidad' => 'unidad', 'tipo' => 'producto'], false);
                $resultado['creados']++;
                $libresProductos = $libresProductos === null ? null : $libresProductos - 1;
            } catch (DomainException $e) {
                $this->error($resultado, $item['linea'], $e->getMessage());
            }
        }

        return $resultado;
    }

    /**
     * @param list<string> $fila
     * @return array{0: array<int, string>, 1: array<int, string>} columnas de producto y de «Aplica a», por posición
     */
    private function titulos(array $fila): array
    {
        $columnas = [];
        $aplica = [];
        foreach ($fila as $i => $titulo) {
            $clave = self::clave($titulo);
            if (preg_match('/^aplica(?:_a)?_(.+)$/', $clave, $m)) {
                $aplica[$i] = self::SINONIMOS_APLICA[$m[1]] ?? $m[1];
            } elseif (isset(self::COLUMNAS[$clave])) {
                $columnas[$i] = self::COLUMNAS[$clave];
            }
        }

        return [$columnas, $aplica];
    }

    /**
     * Junta las filas de un mismo producto: mismo código, o nombre vacío debajo (solo trae «Aplica a»).
     *
     * @param list<list<string>> $filas
     * @param array<int, string> $columnas
     * @param array<int, string> $aplica
     * @param array<string, mixed> $resultado
     * @return list<array{linea: int, datos: array<string, mixed>, aplica_a: list<array<string, string>>}>
     */
    private function agrupar(array $filas, array $columnas, array $aplica, array &$resultado): array
    {
        $items = [];
        $porClave = [];
        $ultimo = null;
        foreach ($filas as $n => $fila) {
            $linea = $n + 2;
            if (HojaCalculo::vacia($fila)) {
                continue;
            }
            if ($n >= self::MAX_FILAS) {
                $this->error($resultado, $linea, 'se cargaron solo las primeras ' . self::MAX_FILAS . ' filas. Divide el archivo.');
                break;
            }

            $valores = [];
            foreach ($columnas as $i => $campo) {
                $valor = trim((string) ($fila[$i] ?? ''));
                if ($valor !== '') {
                    $valores[$campo] = $valor;
                }
            }
            $combinacion = [];
            foreach ($aplica as $i => $clave) {
                $valor = trim((string) ($fila[$i] ?? ''));
                if ($valor !== '') {
                    $combinacion[$clave] = $valor;
                }
            }

            $clave = isset($valores['codigo']) ? 'c:' . mb_strtolower($valores['codigo']) : (isset($valores['nombre']) ? 'n:' . mb_strtolower($valores['nombre']) : null);
            $destino = $clave !== null ? ($porClave[$clave] ?? null) : $ultimo;
            if ($destino === null && $clave === null) {
                $this->error($resultado, $linea, 'falta el nombre.');
                continue;
            }

            if ($destino === null) {
                try {
                    $datos = $this->datos($valores);
                } catch (DomainException $e) {
                    $this->error($resultado, $linea, $e->getMessage());
                    continue;
                }
                $items[] = ['linea' => $linea, 'datos' => $datos, 'aplica_a' => []];
                $destino = array_key_last($items);
                $porClave[$clave] = $destino;
            }
            if ($combinacion !== []) {
                $items[$destino]['aplica_a'][] = $combinacion;
            }
            $ultimo = $destino;
        }

        return $items;
    }

    /**
     * @param array<string, string> $valores
     * @return array<string, mixed>
     */
    private function datos(array $valores): array
    {
        $datos = [];
        foreach ($valores as $campo => $valor) {
            if (in_array($campo, self::BOOLEANOS, true)) {
                $datos[$campo] = self::siNo($valor);
            } elseif ($campo === 'tipo') {
                $datos['tipo'] = str_starts_with(self::clave($valor), 'serv') ? 'servicio' : 'producto';
            } elseif ($campo === 'disponibilidad') {
                $datos['disponibilidad'] = self::disponibilidad($valor);
            } elseif (in_array($campo, ['precio', 'precio_oferta', 'precio_mayor'], true)) {
                $datos[$campo] = self::numero($valor);
            } elseif (in_array($campo, ['stock', 'mayor_desde'], true)) {
                $datos[$campo] = (string) (int) round((float) self::numero($valor));
            } elseif ($campo === 'moneda') {
                $datos['moneda'] = self::moneda($valor);
            } else {
                $datos[$campo] = $valor;
            }
        }
        if (isset($datos['precio_mayor']) && ! isset($datos['vende_mayor'])) {
            $datos['vende_mayor'] = true;
        }
        if (isset($datos['stock']) && ! isset($datos['disponibilidad'])) {
            $datos['disponibilidad'] = (int) $datos['stock'] > 0 ? 'disponible' : 'agotado';
        }
        if (! isset($datos['unidad']) && ($datos['tipo'] ?? 'producto') === 'servicio') {
            $datos['unidad'] = 'servicio';
        }

        return $datos;
    }

    /** @param array<string, mixed> $datos */
    private function existente(array $datos): ?ProductoEntity
    {
        $producto = isset($datos['codigo'])
            ? $this->modeloProductos->where('codigo', $datos['codigo'])->first()
            : $this->modeloProductos->where('nombre', $datos['nombre'] ?? '')->first();

        return $producto instanceof ProductoEntity ? $producto : null;
    }

    /** @return array<string, int> nombre en minúsculas → id */
    private function familiasPorNombre(): array
    {
        $familias = [];
        foreach ($this->modeloFamilias->findAll() as $familia) {
            if ($familia instanceof FamiliaProductoEntity) {
                $familias[mb_strtolower(trim((string) $familia->nombre))] = (int) $familia->id;
            }
        }

        return $familias;
    }

    /** @param array{plan: array<string, mixed>, uso: array<string, int>} $resumen */
    private function libres(array $resumen, string $tope, string $uso): ?int
    {
        $maximo = (int) ($resumen['plan'][$tope] ?? 0);

        return $maximo > 0 ? max(0, $maximo - (int) ($resumen['uso'][$uso] ?? 0)) : null;
    }

    /** @param array<string, mixed> $resultado */
    private function error(array &$resultado, int $linea, string $mensaje): void
    {
        if (count($resultado['errores']) < self::MAX_ERRORES) {
            $resultado['errores'][] = "Fila {$linea}: " . lcfirst($mensaje);
        }
    }

    public static function clave(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $texto = preg_replace('/\(.*?\)/', '', $texto) ?? $texto;

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $texto), '_');
    }

    private static function siNo(string $valor): bool
    {
        return in_array(self::clave($valor), ['si', 's', 'x', '1', 'true', 'yes', 'y', 'verdadero', 'ok'], true);
    }

    private static function disponibilidad(string $valor): string
    {
        $clave = self::clave($valor);

        return match (true) {
            str_contains($clave, 'agot'), $clave === 'no', $clave === 'sin_stock' => 'agotado',
            str_contains($clave, 'pedido') => 'pedido',
            default => 'disponible',
        };
    }

    /** «S/ 1,250.50», «1.250,50» o «350» → «1250.50». */
    private static function numero(string $valor): string
    {
        $texto = preg_replace('/[^0-9,.\-]/', '', $valor) ?? '';
        if (str_contains($texto, ',') && str_contains($texto, '.')) {
            $texto = strrpos($texto, ',') > strrpos($texto, '.') ? str_replace(['.', ','], ['', '.'], $texto) : str_replace(',', '', $texto);
        } elseif (str_contains($texto, ',')) {
            $texto = preg_match('/^-?\d{1,3}(,\d{3})+$/', $texto) ? str_replace(',', '', $texto) : str_replace(',', '.', $texto);
        }
        if ($texto === '' || ! is_numeric($texto)) {
            throw new DomainException("«{$valor}» no es un número.");
        }

        return $texto;
    }

    private static function moneda(string $valor): string
    {
        $clave = self::clave($valor);

        return match (true) {
            in_array($clave, ['s', 's_', 'sol', 'soles', 'pen'], true) || str_starts_with(trim($valor), 'S/') => 'PEN',
            in_array($clave, ['usd', 'dolar', 'dolares', 'us'], true) || trim($valor) === '$' => 'USD',
            default => strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', $valor), 0, 3)) ?: 'PEN',
        };
    }
}
