<?php

namespace Belly\Catalogo\UseCases;

use Belly\Catalogo\Entities\ProductoEntity;
use Belly\Catalogo\Models\FamiliaProductoModel;
use Belly\Catalogo\Models\ProductoModel;
use DomainException;

/**
 * Productos o servicios de la empresa. Lo común (precio, unidad, imagen) va en campos fijos
 * y lo propio de cada negocio (talla, marca, duración...) en una lista libre de "detalles".
 */
class ProductoUseCase
{
    private const MAX_DETALLES = 20;
    private const MAX_IMAGENES = 8;
    private const MAX_VARIANTES = 4;
    private const LIMITE_LISTADO = 500;
    private const MAX_APLICA_A = 200;

    private ProductoModel $productos;
    private FamiliaProductoModel $familias;

    public function __construct(?ProductoModel $productos = null, ?FamiliaProductoModel $familias = null)
    {
        $this->productos = $productos ?? new ProductoModel();
        $this->familias = $familias ?? new FamiliaProductoModel();
    }

    /**
     * @param array{q?:mixed, id_familia?:mixed, activo?:mixed, tipo?:mixed} $filtros id_familia = "sin" para los que no tienen familia
     * @return list<array<string, mixed>>
     */
    public function listar(array $filtros = []): array
    {
        $consulta = $this->productos->orderBy('destacado', 'DESC')->orderBy('orden', 'ASC')->orderBy('nombre', 'ASC');

        $busqueda = trim((string) ($filtros['q'] ?? ''));
        if ($busqueda !== '') {
            $consulta->groupStart()
                ->like('nombre', $busqueda)
                ->orLike('codigo', $busqueda)
                ->orLike('descripcion', $busqueda)
                ->groupEnd();
        }

        $familia = $filtros['id_familia'] ?? null;
        if ($familia === 'sin') {
            $consulta->where('id_familia', null);
        } elseif ($familia !== null && $familia !== '' && (int) $familia > 0) {
            $consulta->where('id_familia', (int) $familia);
        }

        $tipo = trim((string) ($filtros['tipo'] ?? ''));
        if (in_array($tipo, ['producto', 'servicio'], true)) {
            $consulta->where('tipo', $tipo);
        }

        $activo = $filtros['activo'] ?? null;
        if ($activo !== null && $activo !== '') {
            $consulta->where('activo', filter_var($activo, FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        }

        $productos = $consulta->findAll(self::LIMITE_LISTADO);
        $nombresFamilia = $this->nombresFamilia();

        return array_map(fn (ProductoEntity $p): array => $this->aArray($p, $nombresFamilia), $productos);
    }

    /** @return array<string, mixed> */
    public function obtener(int $id): array
    {
        return $this->aArray($this->buscar($id), $this->nombresFamilia());
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function crear(array $datos, bool $exigirCupo = true): array
    {
        if ($exigirCupo) {
            cupo()->exigirProductos();
        }
        $fila = $this->normalizar($datos + ['tipo' => $datos['tipo'] ?? 'producto']) + [
            'id_empresa' => $this->idEmpresa(),
            'activo' => array_key_exists('activo', $datos) ? ($datos['activo'] ? 1 : 0) : 1,
        ];
        if (! isset($fila['tipo'])) {
            $fila['tipo'] = 'producto';
        }
        $id = $this->productos->insert($fila);
        $this->verificar($id);

        return $this->obtener((int) $id);
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function actualizar(int $id, array $datos): array
    {
        $producto = $this->buscar($id);

        $cambios = $this->normalizar($datos + [
            'nombre' => $producto->nombre,
            'moneda' => $producto->moneda,
        ]);
        if (array_key_exists('activo', $datos)) {
            $cambios['activo'] = $datos['activo'] ? 1 : 0;
        }
        $cambios['id_empresa'] = $producto->id_empresa;

        $this->verificar($this->productos->update($id, $cambios) ? $id : false);

        return $this->obtener($id);
    }

    /** @return array<string, mixed> */
    public function cambiarEstado(int $id, bool $activo): array
    {
        return $this->actualizar($id, ['activo' => $activo]);
    }

    public function eliminar(int $id): void
    {
        $this->buscar($id);
        $this->productos->delete($id);
    }

    private function buscar(int $id): ProductoEntity
    {
        $producto = $this->productos->find($id);
        if ($producto === null) {
            throw new DomainException('No encontramos ese producto.');
        }

        return $producto;
    }

    /**
     * Deja los datos listos para guardar. Solo toma las claves recibidas.
     *
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    private function normalizar(array $datos): array
    {
        $fila = [];

        if (array_key_exists('nombre', $datos)) {
            $fila['nombre'] = trim((string) $datos['nombre']);
        }
        if (array_key_exists('tipo', $datos)) {
            $tipo = strtolower(trim((string) $datos['tipo']));
            $fila['tipo'] = in_array($tipo, ['producto', 'servicio'], true) ? $tipo : 'producto';
        }
        foreach (['descripcion', 'resumen', 'codigo', 'marca', 'unidad', 'imagen_url'] as $campo) {
            if (array_key_exists($campo, $datos)) {
                $texto = trim((string) ($datos[$campo] ?? ''));
                $fila[$campo] = $texto !== '' ? $texto : null;
            }
        }
        if (array_key_exists('precio', $datos)) {
            $fila['precio'] = $this->precio($datos['precio']);
        }
        if (array_key_exists('precio_oferta', $datos)) {
            $fila['precio_oferta'] = $this->precio($datos['precio_oferta']);
        }
        if (array_key_exists('moneda', $datos)) {
            $fila['moneda'] = strtoupper(trim((string) $datos['moneda'])) ?: 'PEN';
        }
        if (array_key_exists('id_familia', $datos)) {
            $fila['id_familia'] = $this->familia($datos['id_familia']);
        }
        if (array_key_exists('disponibilidad', $datos)) {
            $opcion = (string) $datos['disponibilidad'];
            $fila['disponibilidad'] = in_array($opcion, ['disponible', 'agotado', 'pedido'], true) ? $opcion : 'disponible';
        }
        if (array_key_exists('destacado', $datos)) {
            $fila['destacado'] = $datos['destacado'] ? 1 : 0;
        }
        if (array_key_exists('visible_catalogo', $datos)) {
            $fila['visible_catalogo'] = $datos['visible_catalogo'] ? 1 : 0;
        }
        if (array_key_exists('orden', $datos)) {
            $fila['orden'] = max(0, (int) $datos['orden']);
        }
        if (array_key_exists('detalles', $datos)) {
            $fila['detalles'] = json_encode($this->detalles($datos['detalles']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('imagenes', $datos)) {
            $fila['imagenes'] = json_encode(self::imagenes($datos['imagenes']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('variantes', $datos)) {
            $fila['variantes'] = json_encode(self::variantes($datos['variantes']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('etiqueta', $datos)) {
            $etiqueta = mb_substr(trim((string) ($datos['etiqueta'] ?? '')), 0, 20);
            $fila['etiqueta'] = $etiqueta !== '' ? $etiqueta : null;
        }
        if (array_key_exists('stock', $datos)) {
            $fila['stock'] = $this->entero($datos['stock'], 'El stock');
        }
        if (array_key_exists('vende_mayor', $datos)) {
            $fila['vende_mayor'] = $datos['vende_mayor'] ? 1 : 0;
        }
        if (array_key_exists('precio_mayor', $datos)) {
            $fila['precio_mayor'] = $this->precio($datos['precio_mayor']);
        }
        if (array_key_exists('mayor_desde', $datos)) {
            $minimo = $this->entero($datos['mayor_desde'], 'La cantidad mínima por mayor');
            $fila['mayor_desde'] = $minimo !== null && $minimo > 0 ? $minimo : null;
        }
        if (array_key_exists('equivalentes', $datos)) {
            $codigos = array_unique(array_filter(array_map('trim', preg_split('/[,;\n]+/', (string) ($datos['equivalentes'] ?? '')) ?: [])));
            $fila['equivalentes'] = $codigos !== [] ? mb_substr(implode(', ', $codigos), 0, 500) : null;
        }
        if (array_key_exists('aplica_a', $datos)) {
            $fila['aplica_a'] = json_encode(self::aplicaA($datos['aplica_a']), JSON_UNESCAPED_UNICODE);
        }

        return $fila;
    }

    /**
     * A qué aplica el producto: filas como {marca: Toyota, modelo: Hilux, anio: 2016-2022}.
     * Las claves son las de los datos que pide el asistente IA.
     *
     * @return list<array<string, string>>
     */
    public static function aplicaA(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }
        $filas = [];
        foreach (is_array($valor) ? $valor : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }
            $limpia = [];
            foreach ($fila as $clave => $dato) {
                $clave = substr(trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $clave)) ?? '', '_'), 0, 30);
                $dato = is_scalar($dato) ? mb_substr(trim((string) $dato), 0, 120) : '';
                if ($clave !== '' && $dato !== '' && count($limpia) < 10) {
                    $limpia[$clave] = $dato;
                }
            }
            if ($limpia !== []) {
                $filas[] = $limpia;
            }
        }

        return array_slice($filas, 0, self::MAX_APLICA_A);
    }

    private function entero(mixed $valor, string $nombre): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (! is_numeric($valor) || (int) $valor < 0 || (int) $valor > 10_000_000) {
            throw new DomainException($nombre . ' debe ser un número entero de 0 en adelante.');
        }

        return (int) $valor;
    }

    /** @return list<string> */
    public static function imagenes(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }
        if (! is_array($valor)) {
            return [];
        }

        $urls = [];
        foreach ($valor as $url) {
            $texto = mb_substr(trim((string) $url), 0, 500);
            if ($texto !== '' && ! in_array($texto, $urls, true)) {
                $urls[] = $texto;
            }
        }

        return array_slice($urls, 0, self::MAX_IMAGENES);
    }

    /** @return list<array{nombre:string, opciones:list<string>}> */
    public static function variantes(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }
        if (! is_array($valor)) {
            return [];
        }

        $variantes = [];
        foreach ($valor as $item) {
            if (! is_array($item)) {
                continue;
            }
            $nombre = mb_substr(trim((string) ($item['nombre'] ?? '')), 0, 40);
            $opciones = [];
            foreach (is_array($item['opciones'] ?? null) ? $item['opciones'] : [] as $opcion) {
                $texto = mb_substr(trim((string) $opcion), 0, 40);
                if ($texto !== '' && ! in_array($texto, $opciones, true)) {
                    $opciones[] = $texto;
                }
            }
            if ($nombre !== '' && $opciones !== []) {
                $variantes[] = ['nombre' => $nombre, 'opciones' => array_slice($opciones, 0, 20)];
            }
        }

        return array_slice($variantes, 0, self::MAX_VARIANTES);
    }

    private function precio(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $texto = str_replace(',', '.', trim((string) $valor));
        if (! is_numeric($texto)) {
            throw new DomainException('El precio debe ser un número.');
        }

        return number_format((float) $texto, 2, '.', '');
    }

    private function familia(mixed $valor): ?int
    {
        if ($valor === null || $valor === '' || (int) $valor === 0) {
            return null;
        }
        if ($this->familias->find((int) $valor) === null) {
            throw new DomainException('Esa familia ya no existe.');
        }

        return (int) $valor;
    }

    /** @return list<array{nombre:string, valor:string}> */
    private function detalles(mixed $valor): array
    {
        if (! is_array($valor)) {
            return [];
        }

        $detalles = [];
        foreach ($valor as $item) {
            $nombre = mb_substr(trim((string) ($item['nombre'] ?? '')), 0, 60);
            $contenido = mb_substr(trim((string) ($item['valor'] ?? '')), 0, 255);
            if ($nombre !== '' && $contenido !== '') {
                $detalles[] = ['nombre' => $nombre, 'valor' => $contenido];
            }
        }

        return array_slice($detalles, 0, self::MAX_DETALLES);
    }

    /** @return array<int, string> */
    private function nombresFamilia(): array
    {
        $nombres = [];
        foreach ($this->familias->findAll() as $familia) {
            $nombres[$familia->id] = $familia->nombre;
        }

        return $nombres;
    }

    /** @param int|string|false $resultado */
    private function verificar($resultado): void
    {
        if ($resultado === false || $resultado === 0) {
            $errores = $this->productos->errors();
            throw new DomainException($errores !== [] ? (string) reset($errores) : 'No se pudo guardar el producto.');
        }
    }

    private function idEmpresa(): int
    {
        helper('vip2system');
        $id = id_empresa_sesion();
        if ($id === null) {
            throw new DomainException('No se pudo identificar tu empresa.');
        }

        return $id;
    }

    /**
     * @param array<int, string> $nombresFamilia
     * @return array<string, mixed>
     */
    private function aArray(ProductoEntity $producto, array $nombresFamilia): array
    {
        return [
            'id' => $producto->id,
            'id_familia' => $producto->id_familia,
            'familia' => $producto->id_familia !== null ? ($nombresFamilia[$producto->id_familia] ?? null) : null,
            'nombre' => $producto->nombre,
            'tipo' => in_array((string) ($producto->tipo ?? ''), ['producto', 'servicio'], true) ? $producto->tipo : 'producto',
            'descripcion' => $producto->descripcion,
            'resumen' => $producto->resumen ?? null,
            'codigo' => $producto->codigo,
            'marca' => $producto->marca ?? null,
            'precio' => $producto->precio,
            'precio_oferta' => $producto->precio_oferta ?? null,
            'moneda' => $producto->moneda,
            'unidad' => $producto->unidad,
            'imagen_url' => $producto->imagen_url,
            'detalles' => is_array($producto->detalles) ? $producto->detalles : [],
            'imagenes' => self::imagenes($producto->imagenes),
            'variantes' => self::variantes($producto->variantes),
            'etiqueta' => $producto->etiqueta ?? null,
            'disponibilidad' => in_array((string) ($producto->disponibilidad ?? ''), ['disponible', 'agotado', 'pedido'], true)
                ? $producto->disponibilidad
                : 'disponible',
            'destacado' => (bool) ($producto->destacado ?? false),
            'visible_catalogo' => (bool) ($producto->visible_catalogo ?? true),
            'orden' => (int) ($producto->orden ?? 0),
            'activo' => $producto->activo,
            'stock' => $producto->stock ?? null,
            'vende_mayor' => (bool) ($producto->vende_mayor ?? false),
            'precio_mayor' => $producto->precio_mayor ?? null,
            'mayor_desde' => $producto->mayor_desde ?? null,
            'equivalentes' => $producto->equivalentes ?? null,
            'aplica_a' => self::aplicaA($producto->aplica_a ?? null),
        ];
    }
}
