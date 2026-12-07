<?php

namespace Belly\AgenteIa\Domain;

/**
 * Qué herramientas usa un asistente y cómo: los datos que pide para identificar lo que busca el cliente
 * (placa y VIN en repuestos, talla en ropa, nada en servicios…), si lee fotos, si envía fotos de productos,
 * cómo trata el stock y la venta por mayor, y las frases fijas que usa al pasar el chat.
 */
final class ConfigHerramientas
{
    public const MAX_CAMPOS = 8;
    public const TIPOS = ['identificador', 'dato'];
    /** texto = cualquier cosa · numero = año, talla numérica… · placa y vin se validan con su formato. */
    public const FORMATOS = ['texto', 'numero', 'placa', 'vin'];

    private const MENSAJE_SIN_RESULTADO = 'No lo encuentro en lo que tengo registrado, te paso con una persona de nuestro equipo.';
    private const MENSAJE_SOLO_MENOR = 'Ese producto solo lo vendemos por unidad, te paso con una persona para cotizarte por cantidad.';
    private const MENSAJE_COMPRA = 'Perfecto, te paso con una persona de nuestro equipo para confirmar el pago y la entrega.';

    /** @return array<string, mixed> */
    public static function porDefecto(): array
    {
        return [
            'activo' => false,
            'campos' => [],
            'leer_fotos' => false,
            'enviar_fotos' => true,
            'stock_visible' => false,
            'venta_mayor' => false,
            'registrar_faltantes' => false,
            'nombre_faltantes' => 'Pendientes por registrar',
            'mensaje_sin_resultado' => self::MENSAJE_SIN_RESULTADO,
            'mensaje_solo_menor' => self::MENSAJE_SOLO_MENOR,
            'mensaje_compra' => self::MENSAJE_COMPRA,
        ];
    }

    /**
     * Puntos de partida por tipo de negocio. Después se ajustan a mano.
     *
     * @return array<string, array{nombre: string, descripcion: string, config: array<string, mixed>}>
     */
    public static function plantillas(): array
    {
        $base = ['activo' => true] + self::porDefecto();

        return [
            'tienda' => [
                'nombre' => 'Tienda',
                'descripcion' => 'Busca productos, envía sus fotos y dice el precio. Sirve para casi cualquier negocio que vende productos.',
                'config' => array_merge($base, ['venta_mayor' => true]),
            ],
            'servicios' => [
                'nombre' => 'Servicios',
                'descripcion' => 'Explica tus servicios y precios, y pasa a una persona para agendar o cerrar la venta.',
                'config' => array_merge($base, ['enviar_fotos' => false]),
            ],
            'repuestos' => [
                'nombre' => 'Productos que dependen del cliente',
                'descripcion' => 'Primero pide un dato del cliente (por ejemplo placa, modelo o talla) y solo ofrece lo que le corresponde. Ejemplo: repuestos de vehículos.',
                'config' => array_merge($base, [
                    'campos' => [
                        ['clave' => 'placa', 'etiqueta' => 'Placa', 'tipo' => 'identificador', 'formato' => 'placa', 'prefijo' => null],
                        ['clave' => 'vin', 'etiqueta' => 'VIN', 'tipo' => 'identificador', 'formato' => 'vin', 'prefijo' => 10],
                        ['clave' => 'marca', 'etiqueta' => 'Marca', 'tipo' => 'dato', 'formato' => 'texto', 'prefijo' => null],
                        ['clave' => 'modelo', 'etiqueta' => 'Modelo', 'tipo' => 'dato', 'formato' => 'texto', 'prefijo' => null],
                        ['clave' => 'anio', 'etiqueta' => 'Año', 'tipo' => 'dato', 'formato' => 'numero', 'prefijo' => null],
                        ['clave' => 'motor', 'etiqueta' => 'Motor', 'tipo' => 'dato', 'formato' => 'texto', 'prefijo' => null],
                    ],
                    'leer_fotos' => true,
                    'venta_mayor' => true,
                    'registrar_faltantes' => true,
                    'nombre_faltantes' => 'Placas nuevas por registrar',
                ]),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function normalizar(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }
        $d = is_array($valor) ? $valor : [];
        $base = self::porDefecto();

        $campos = [];
        foreach (is_array($d['campos'] ?? null) ? $d['campos'] : [] as $campo) {
            $campo = self::campo($campo);
            if ($campo !== null && ! isset($campos[$campo['clave']])) {
                $campos[$campo['clave']] = $campo;
            }
        }

        $config = ['activo' => (bool) ($d['activo'] ?? $base['activo']), 'campos' => array_slice(array_values($campos), 0, self::MAX_CAMPOS)];
        foreach (['leer_fotos', 'enviar_fotos', 'stock_visible', 'venta_mayor', 'registrar_faltantes'] as $clave) {
            $config[$clave] = (bool) ($d[$clave] ?? $base[$clave]);
        }
        foreach (['nombre_faltantes' => 60, 'mensaje_sin_resultado' => 200, 'mensaje_solo_menor' => 200, 'mensaje_compra' => 200] as $clave => $largo) {
            $texto = trim(preg_replace('/\s+/u', ' ', (string) ($d[$clave] ?? '')) ?? '');
            $config[$clave] = $texto !== '' ? mb_substr($texto, 0, $largo) : $base[$clave];
        }

        return $config;
    }

    /** @param array<string, mixed> $config @return list<array<string, mixed>> */
    public static function identificadores(array $config): array
    {
        return array_values(array_filter($config['campos'], static fn (array $c): bool => $c['tipo'] === 'identificador'));
    }

    /** @return array{clave: string, etiqueta: string, tipo: string, formato: string, prefijo: ?int}|null */
    private static function campo(mixed $campo): ?array
    {
        if (! is_array($campo)) {
            return null;
        }
        $etiqueta = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($campo['etiqueta'] ?? '')) ?? ''), 0, 40);
        $clave = self::clave((string) ($campo['clave'] ?? '') ?: $etiqueta);
        if ($clave === '' || $etiqueta === '') {
            return null;
        }
        $tipo = in_array($campo['tipo'] ?? '', self::TIPOS, true) ? $campo['tipo'] : 'dato';
        $formato = in_array($campo['formato'] ?? '', self::FORMATOS, true) ? $campo['formato'] : 'texto';
        $prefijo = isset($campo['prefijo']) && is_numeric($campo['prefijo']) ? (int) $campo['prefijo'] : null;
        if ($tipo !== 'identificador' || $prefijo === null || $prefijo < 3 || $prefijo > 30) {
            $prefijo = null;
        }

        return ['clave' => $clave, 'etiqueta' => $etiqueta, 'tipo' => $tipo, 'formato' => $formato, 'prefijo' => $prefijo];
    }

    /** «Año de fabricación» → «ano_de_fabricacion». */
    public static function clave(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $texto = preg_replace('/[^a-z0-9]+/', '_', $texto) ?? '';

        return substr(trim($texto, '_'), 0, 30);
    }
}
