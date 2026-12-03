<?php

namespace Belly\Services;

/**
 * Lo que cada plan puede usar de verdad. Los cupos (chats, personas, números)
 * los sigue midiendo CupoPlan; aquí va lo que el plan incluye o no incluye.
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

    /** @var array<string, array{0: string, 1: string}> qué es, y desde qué plan */
    private const TEXTO = [
        'catalogo' => ['el catálogo', 'Negocio'],
        'citas' => ['las citas', 'Negocio'],
        'recordatorios' => ['los recordatorios', 'Negocio'],
        'lista_negra' => ['la lista negra', 'Negocio'],
        'app' => ['la app del asesor', 'Negocio'],
        'reparto' => ['el reparto automático', 'Equipo'],
        'supervision' => ['la supervisión', 'Equipo'],
        'envios' => ['los envíos masivos', 'Equipo'],
        'dashboard' => ['el dashboard', 'Equipo'],
        'ia' => ['el asistente IA', 'Equipo'],
    ];

    /** @return array<string, bool> */
    public static function deClave(string $clave): array
    {
        $modulos = array_fill_keys(array_keys(self::TEXTO), false);
        $clave = strtolower(trim($clave));

        if ($clave === 'gratis') {
            foreach (['catalogo', 'citas', 'recordatorios'] as $modulo) {
                $modulos[$modulo] = true;
            }

            return $modulos;
        }

        foreach (['catalogo', 'citas', 'recordatorios', 'lista_negra', 'app'] as $modulo) {
            $modulos[$modulo] = true;
        }
        if (in_array($clave, ['pro', 'empresa'], true)) {
            foreach (['reparto', 'supervision', 'envios', 'dashboard', 'ia'] as $modulo) {
                $modulos[$modulo] = true;
            }
        }

        return $modulos;
    }

    /** @return array<string, bool> */
    public static function todos(): array
    {
        return array_fill_keys(array_keys(self::TEXTO), true);
    }

    public static function permite(int $idEmpresa, string $modulo): bool
    {
        if ($idEmpresa <= 0 || ! isset(self::TEXTO[$modulo])) {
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
        [$que, $plan] = self::TEXTO[$modulo] ?? ['esta parte', 'un plan superior'];
        if ($modulo === 'ia') {
            return 'Tu plan no incluye ' . $que . '. Está en el plan ' . $plan . ', o lo agregas en Membresía.';
        }

        return 'Tu plan no incluye ' . $que . '. Está en el plan ' . $plan . '.';
    }
}
