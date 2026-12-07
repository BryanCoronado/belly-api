<?php

namespace Belly\AgenteIa\Domain;

/** Limpia y valida los datos con los que se identifica lo que busca el cliente (placa, VIN, códigos…). */
final class Identificador
{
    /** El VIN tiene 17 caracteres y nunca usa I, O ni Q (se confunden con 1 y 0). */
    private const PATRON_VIN = '/^[A-HJ-NPR-Z0-9]{17}$/';

    public static function normalizar(string $valor, string $formato): string
    {
        $valor = trim($valor);
        if (in_array($formato, ['placa', 'vin'], true)) {
            return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $valor) ?? '');
        }
        if ($formato === 'numero') {
            return preg_replace('/[^0-9.,\-]/', '', $valor) ?? '';
        }

        return mb_substr(mb_strtoupper(preg_replace('/\s+/u', ' ', $valor) ?? ''), 0, 80);
    }

    /** El valor ya normalizado tiene la forma esperada. */
    public static function valido(string $valor, string $formato): bool
    {
        return match ($formato) {
            'vin' => preg_match(self::PATRON_VIN, $valor) === 1,
            'placa' => preg_match('/^[A-Z0-9]{5,8}$/', $valor) === 1 && preg_match('/[A-Z]/', $valor) === 1 && preg_match('/[0-9]/', $valor) === 1,
            'numero' => $valor !== '' && preg_match('/[0-9]/', $valor) === 1,
            default => $valor !== '',
        };
    }

    /** Texto comparable: minúsculas, sin tildes y sin signos. */
    public static function comparable(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return preg_replace('/[^a-z0-9]+/', '', $texto) ?? '';
    }
}
