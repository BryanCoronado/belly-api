<?php

namespace Belly\AgenteIa\Domain;

/**
 * Lo que la IA puede decir de un producto. Las reglas de stock y precio se aplican aquí y no en el prompt,
 * para que la IA no pueda decir algo que no debe aunque se equivoque:
 * - Por menor no recibe la cantidad en stock (salvo que la empresa lo permita), solo si hay o no.
 * - Por mayor solo recibe precio y stock si el producto está en la lista de venta por mayor.
 */
final class OfertaProducto
{
    /**
     * @param array<string, mixed> $p fila del producto
     * @param array<string, mixed> $config ConfigHerramientas normalizada
     * @param string $compatibilidad resultado de Compatibilidad::evaluar
     * @return array<string, mixed>
     */
    public static function presentar(array $p, array $config, bool $porMayor, ?int $cantidad, string $compatibilidad): array
    {
        $stock = isset($p['stock']) && $p['stock'] !== null && $p['stock'] !== '' ? (int) $p['stock'] : null;
        $hay = $stock !== null ? $stock > 0 : ($p['disponibilidad'] ?? 'disponible') !== 'agotado';
        $aPedido = $stock === null && ($p['disponibilidad'] ?? '') === 'pedido';
        $moneda = (string) ($p['moneda'] ?? 'PEN');

        $oferta = [
            'id' => (int) $p['id'],
            'nombre' => (string) $p['nombre'],
            'marca' => self::texto($p['marca'] ?? null),
            'codigo' => self::texto($p['codigo'] ?? null),
            'equivalentes' => self::texto($p['equivalentes'] ?? null),
            'compatibilidad' => $compatibilidad,
            'disponible' => $aPedido ? 'a pedido' : ($hay ? 'sí' : 'no, agotado'),
            'tiene_foto' => self::foto($p) !== null,
        ];
        if (! $hay) {
            $oferta['indicacion'] = 'Sin stock: di «' . $config['mensaje_sin_resultado'] . '» y llama a pasar_a_asesor.';

            return $oferta;
        }

        $vendeMayor = $config['venta_mayor'] && ! empty($p['vende_mayor']) && is_numeric($p['precio_mayor'] ?? null);
        if (! $porMayor) {
            $oferta['tipo_venta'] = 'menor';
            $oferta['precio'] = self::precio($p['precio_oferta'] ?? null, $moneda) ?? self::precio($p['precio'] ?? null, $moneda) ?? 'a consultar';
            if (self::precio($p['precio_oferta'] ?? null, $moneda) !== null && self::precio($p['precio'] ?? null, $moneda) !== null) {
                $oferta['precio_normal'] = self::precio($p['precio'], $moneda);
            }
            if ($config['stock_visible'] && $stock !== null) {
                $oferta['stock'] = $stock;
            }

            return $oferta;
        }

        if (! $vendeMayor) {
            $oferta['tipo_venta'] = 'solo menor';
            $oferta['indicacion'] = 'No se vende por mayor: di «' . $config['mensaje_solo_menor'] . '» y llama a pasar_a_asesor.';

            return $oferta;
        }

        $oferta['tipo_venta'] = 'mayor';
        $oferta['precio'] = self::precio($p['precio_mayor'], $moneda);
        if ($stock !== null) {
            $oferta['stock'] = $stock;
        }
        $minimo = isset($p['mayor_desde']) && (int) $p['mayor_desde'] > 0 ? (int) $p['mayor_desde'] : null;
        if ($minimo !== null) {
            $oferta['minimo_por_mayor'] = $minimo;
        }
        if ($cantidad !== null && $minimo !== null && $cantidad < $minimo) {
            $oferta['indicacion'] = "El precio por mayor es desde {$minimo} unidades; para {$cantidad} aplica el precio por menor (" . (self::precio($p['precio'] ?? null, $moneda) ?? 'a consultar') . ').';
        } elseif ($cantidad !== null && $stock !== null && $cantidad > $stock) {
            $oferta['indicacion'] = "Solo hay {$stock} unidades, no alcanza para {$cantidad}: ofrece las {$stock} o pasa a un vendedor.";
        }

        return $oferta;
    }

    /** @param array<string, mixed> $p */
    public static function foto(array $p): ?string
    {
        $url = trim((string) ($p['imagen_url'] ?? ''));
        if ($url === '') {
            $imagenes = is_string($p['imagenes'] ?? null) ? json_decode($p['imagenes'], true) : ($p['imagenes'] ?? null);
            $url = is_array($imagenes) && isset($imagenes[0]) ? trim((string) $imagenes[0]) : '';
        }

        return $url !== '' ? $url : null;
    }

    private static function precio(mixed $valor, string $moneda): ?string
    {
        if ($valor === null || $valor === '' || ! is_numeric($valor)) {
            return null;
        }
        $simbolo = ['PEN' => 'S/', 'USD' => 'US$', 'EUR' => '€'][$moneda] ?? $moneda;

        return $simbolo . ' ' . number_format((float) $valor, 2, '.', ',');
    }

    private static function texto(mixed $valor): ?string
    {
        $texto = trim((string) ($valor ?? ''));

        return $texto !== '' ? $texto : null;
    }
}
