<?php

namespace Belly\AgenteIa\Domain;

/**
 * Lo que el asistente fue sabiendo en un chat: datos del cliente (placa, modelo, talla…), qué busca,
 * lo que le cotizó y, al pasar el chat, el pedido. Se guarda en la sesión y es lo que ve el vendedor.
 */
final class ContextoAtencion
{
    private const MAX_COTIZADOS = 8;
    private const MAX_FOTOS = 20;

    /** Deja solo claves y valores conocidos (también llega desde el navegador en el chat de prueba). @return array<string, mixed> */
    public static function limpiar(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }
        $d = is_array($valor) ? $valor : [];

        $contexto = [
            'datos' => self::mapa($d['datos'] ?? [], 20, 120),
            'etiquetas' => self::mapa($d['etiquetas'] ?? [], 20, 80),
            'fuente' => isset($d['fuente']) && is_string($d['fuente']) ? mb_substr($d['fuente'], 0, 40) : null,
            'busca' => isset($d['busca']) && is_scalar($d['busca']) ? mb_substr(trim((string) $d['busca']), 0, 255) : null,
            'cotizados' => [],
            'fotos' => [],
            'traspaso' => null,
        ];
        foreach (is_array($d['cotizados'] ?? null) ? array_slice($d['cotizados'], -self::MAX_COTIZADOS) : [] as $c) {
            if (is_array($c) && isset($c['id'], $c['nombre'])) {
                $contexto['cotizados'][] = ['id' => (int) $c['id']] + self::mapa($c, 8, 160);
            }
        }
        foreach (is_array($d['fotos'] ?? null) ? array_slice($d['fotos'], -self::MAX_FOTOS, null, true) : [] as $id => $foto) {
            if (is_array($foto)) {
                $contexto['fotos'][(string) $id] = ['lectura' => self::mapa($foto['lectura'] ?? [], 20, 120)];
            }
        }
        if (is_array($d['traspaso'] ?? null)) {
            $contexto['traspaso'] = self::mapa($d['traspaso'], 10, 300);
        }

        return $contexto;
    }

    /**
     * Si el asistente confirmó datos en líneas «Nombre: Nelson», los anota.
     * No pisa un dato que ya estaba guardado con la herramienta.
     *
     * @param array<string, mixed> $contexto
     * @return array<string, mixed>
     */
    public static function anotarDesdeTexto(array $contexto, string $texto): array
    {
        $contexto = self::limpiar($contexto);
        foreach (preg_split('/\R/u', $texto) ?: [] as $linea) {
            $linea = trim((string) preg_replace('/^[-*•]\s*/u', '', trim((string) $linea)));
            if (! preg_match('/^([^:]{2,40}):\s*(.+)$/u', $linea, $coincide)) {
                continue;
            }
            $etiqueta = trim($coincide[1]);
            $valor = trim($coincide[2]);
            if ($etiqueta === '' || $valor === '' || str_ends_with($etiqueta, '?') || mb_strlen($valor) > 180) {
                continue;
            }
            $clave = ConfigHerramientas::clave($etiqueta);
            if ($clave === '' || isset($contexto['datos'][$clave])) {
                continue;
            }
            $contexto['datos'][$clave] = mb_substr($valor, 0, 120);
            $contexto['etiquetas'][$clave] = mb_substr($etiqueta, 0, 80);
        }

        return self::limpiar($contexto);
    }

    /**
     * @param array<string, mixed> $contexto
     * @param list<array<string, mixed>> $ofertas
     * @return array<string, mixed>
     */
    public static function anotarCotizados(array $contexto, array $ofertas): array
    {
        foreach ($ofertas as $o) {
            if (! isset($o['precio'])) {
                continue;
            }
            $nuevo = [
                'id' => (int) $o['id'],
                'nombre' => (string) $o['nombre'],
                'marca' => (string) ($o['marca'] ?? ''),
                'precio' => (string) $o['precio'],
                'tipo_venta' => (string) ($o['tipo_venta'] ?? 'menor'),
            ];
            $contexto['cotizados'] = array_values(array_filter(
                $contexto['cotizados'],
                static fn (array $c): bool => ! ($c['id'] === $nuevo['id'] && ($c['tipo_venta'] ?? '') === $nuevo['tipo_venta'])
            ));
            $contexto['cotizados'][] = $nuevo;
        }
        $contexto['cotizados'] = array_slice($contexto['cotizados'], -self::MAX_COTIZADOS);

        return $contexto;
    }

    /**
     * Lo que ve el vendedor al recibir el chat.
     *
     * @param array<string, mixed> $contexto
     * @param list<array<string, mixed>> $campos campos de la configuración (para las etiquetas)
     * @return array<string, mixed>
     */
    public static function resumen(array $contexto, array $campos): array
    {
        $etiquetas = array_column($campos, 'etiqueta', 'clave');
        $datos = [];
        foreach ($contexto['datos'] as $clave => $valor) {
            $datos[] = ['etiqueta' => $etiquetas[$clave] ?? ucfirst(str_replace('_', ' ', (string) $clave)), 'valor' => (string) $valor];
        }

        $traspaso = $contexto['traspaso'] ?? null;
        $pedido = null;
        if (is_array($traspaso) && trim((string) ($traspaso['producto'] ?? '')) !== '') {
            $pedido = [
                'producto' => (string) $traspaso['producto'],
                'precio' => (string) ($traspaso['precio'] ?? ''),
                'tipo_venta' => (string) ($traspaso['tipo_venta'] ?? ''),
                'cantidad' => (string) ($traspaso['cantidad'] ?? ''),
            ];
        }

        return [
            'datos' => $datos,
            'fuente' => $contexto['fuente'],
            'busca' => $contexto['busca'],
            'cotizados' => $contexto['cotizados'],
            'pedido' => $pedido,
            'motivo' => is_array($traspaso) ? ($traspaso['motivo'] ?? null) : null,
            'tipo' => is_array($traspaso) ? ($traspaso['tipo'] ?? null) : null,
        ];
    }

    /** @return array<string, string> */
    private static function mapa(mixed $valor, int $maximo, int $largo): array
    {
        $mapa = [];
        foreach (is_array($valor) ? $valor : [] as $clave => $dato) {
            if (count($mapa) >= $maximo) {
                break;
            }
            $clave = mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string) $clave)) ?? '', 0, 30);
            if ($clave !== '' && is_scalar($dato) && trim((string) $dato) !== '') {
                $mapa[$clave] = mb_substr(trim((string) $dato), 0, $largo);
            }
        }

        return $mapa;
    }
}
