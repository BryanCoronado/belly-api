<?php

namespace Belly\AgenteIa\Domain;

/**
 * ¿A este cliente le sirve el producto? Cada producto guarda en «aplica a» filas como
 * {marca: Toyota, modelo: Hilux, anio: 2016-2022, motor: 2GD} o {vin: MR0HA3CD10}.
 * Una fila coincide si todo lo que el cliente dio y la fila menciona calza:
 * - exacta: la fila no pide nada más que el cliente no haya dado.
 * - posible: calza lo que dio, pero la fila pide más datos (p. ej. dio marca y modelo, falta motor).
 */
final class Compatibilidad
{
    public const EXACTA = 'exacta';
    public const POSIBLE = 'posible';
    public const SIN_DATO = 'no registrada';

    /**
     * @param mixed $filas lista de filas «aplica a» del producto
     * @param array<string, string> $datos lo que se sabe del cliente (clave del campo => valor)
     * @param array<string, int> $prefijos campos que se comparan solo por sus primeros N caracteres (VIN → 10)
     * @return string|null null = no le sirve
     */
    public static function evaluar(mixed $filas, array $datos, array $prefijos = []): ?string
    {
        $datos = array_filter(array_map(static fn ($v): string => trim((string) $v), $datos), static fn (string $v): bool => $v !== '');
        $filas = is_array($filas) ? array_values(array_filter($filas, 'is_array')) : [];
        if ($filas === [] || $datos === []) {
            return self::SIN_DATO;
        }

        $mejor = null;
        $evaluable = false;
        foreach ($filas as $fila) {
            $fila = array_filter(array_map(static fn ($v): string => trim((string) $v), $fila), static fn (string $v): bool => $v !== '');
            $comunes = array_intersect_key($fila, $datos);
            if ($comunes === []) {
                continue;
            }
            $evaluable = true;

            $calza = true;
            foreach ($comunes as $clave => $valor) {
                if (! self::valorCoincide($valor, $datos[$clave], $prefijos[$clave] ?? null)) {
                    $calza = false;
                    break;
                }
            }
            if (! $calza) {
                continue;
            }
            if (count($comunes) === count($fila)) {
                return self::EXACTA;
            }
            $mejor = self::POSIBLE;
        }

        return $mejor ?? ($evaluable ? null : self::SIN_DATO);
    }

    /** «2016-2022», «2016+», «Hilux / Fortuner», «MR0HA*» o un valor exacto. */
    public static function valorCoincide(string $esperado, string $dato, ?int $prefijo = null): bool
    {
        foreach (preg_split('/\s*[\/,|]\s*/u', $esperado) ?: [] as $opcion) {
            $opcion = trim($opcion);
            if ($opcion !== '' && self::opcionCoincide($opcion, $dato, $prefijo)) {
                return true;
            }
        }

        return false;
    }

    private static function opcionCoincide(string $opcion, string $dato, ?int $prefijo): bool
    {
        $numero = is_numeric(trim($dato)) ? (float) trim($dato) : null;
        if ($numero !== null && preg_match('/^(\d+(?:\.\d+)?)\s*(?:-|–|a|al|hasta)\s*(\d+(?:\.\d+)?)$/u', $opcion, $m)) {
            return $numero >= min((float) $m[1], (float) $m[2]) && $numero <= max((float) $m[1], (float) $m[2]);
        }
        if ($numero !== null && preg_match('/^(\d+(?:\.\d+)?)\s*(?:\+|o más|en adelante)$/u', $opcion, $m)) {
            return $numero >= (float) $m[1];
        }

        $a = Identificador::comparable($opcion);
        $b = Identificador::comparable($dato);
        if ($a === '' || $b === '') {
            return false;
        }
        if (str_ends_with($opcion, '*')) {
            return str_starts_with($b, $a);
        }
        if ($prefijo !== null) {
            $largo = min($prefijo, strlen($a));

            return strlen($b) >= $largo && substr($a, 0, $largo) === substr($b, 0, $largo);
        }
        if ($numero !== null && is_numeric($opcion)) {
            return (float) $opcion === $numero;
        }

        // «Hilux Revo» del cliente calza con «Hilux» del producto; al revés no (sería otro modelo).
        return $a === $b || (strlen($a) >= 3 && str_starts_with($b, $a));
    }
}
