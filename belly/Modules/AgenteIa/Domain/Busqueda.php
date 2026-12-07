<?php

namespace Belly\AgenteIa\Domain;

/** Convierte lo que escribe el cliente («pastillas de freno delanteras») en palabras para buscar en el catálogo. */
final class Busqueda
{
    private const VACIAS = [
        'de', 'del', 'la', 'las', 'el', 'los', 'un', 'una', 'unos', 'unas', 'para', 'por', 'con', 'sin', 'mi', 'tu', 'su',
        'que', 'y', 'o', 'a', 'en', 'al', 'me', 'se', 'lo', 'le', 'quiero', 'busco', 'necesito', 'tienes', 'tiene', 'tienen',
        'hay', 'precio', 'cuanto', 'cuesta', 'vale', 'favor', 'hola', 'algun', 'alguna', 'tendras', 'venden', 'vendes',
    ];
    private const MAX_PALABRAS = 6;

    /** @return list<string> */
    public static function palabras(string $consulta): array
    {
        $texto = mb_strtolower($consulta);
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $palabras = [];
        foreach (preg_split('/[^a-z0-9\-]+/', $texto) ?: [] as $palabra) {
            $palabra = trim($palabra, '-');
            if (strlen($palabra) < 2 || in_array($palabra, self::VACIAS, true)) {
                continue;
            }
            $palabra = self::singular($palabra);
            if (! in_array($palabra, $palabras, true)) {
                $palabras[] = $palabra;
            }
        }

        return array_slice($palabras, 0, self::MAX_PALABRAS);
    }

    /** Cuántas de las palabras aparecen en el texto del producto. @param list<string> $palabras */
    public static function puntaje(array $palabras, string $texto): int
    {
        $texto = Identificador::comparable(str_replace(['-', ' '], '', $texto)) . ' ' . mb_strtolower($texto);
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $puntos = 0;
        foreach ($palabras as $palabra) {
            if (str_contains($texto, $palabra) || str_contains($texto, str_replace('-', '', $palabra))) {
                $puntos++;
            }
        }

        return $puntos;
    }

    private static function singular(string $palabra): string
    {
        if (preg_match('/[0-9]/', $palabra)) {
            return $palabra;
        }
        if (strlen($palabra) > 5 && preg_match('/(?:[rlnd])es$/', $palabra)) {
            return substr($palabra, 0, -2);
        }
        if (strlen($palabra) > 4 && str_ends_with($palabra, 's')) {
            return substr($palabra, 0, -1);
        }

        return $palabra;
    }
}
