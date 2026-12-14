<?php

namespace Belly\AgenteIa\Domain;

/** Arma lo que la IA lee antes de contestar: quién es, cómo habla, qué sabe y cuándo debe pasar el chat a una persona. */
final class Indicaciones
{
    public const MODELOS = ['gpt-4o-mini', 'gpt-4.1-mini', 'gpt-4o', 'gpt-4.1'];
    public const TONOS = [
        'amable' => 'cercano, cálido y amable',
        'formal' => 'formal, respetuoso y profesional',
        'directo' => 'breve, claro y directo',
        'divertido' => 'alegre y con buena energía, usando algún emoji',
    ];

    /** Lo máximo que se envía de conocimiento y catálogo en cada respuesta (para que sea rápido y económico). */
    public const MAX_CONOCIMIENTO = 40000;
    public const MAX_CATALOGO = 15000;
    /** Mensajes anteriores del chat que la IA ve para tener contexto. */
    public const MAX_HISTORIAL = 20;

    /**
     * @param array{nombre: string, instrucciones: ?string, tono: string} $agente
     * @param list<array{titulo: string, contenido: string}> $conocimiento
     * @param array<string, mixed>|null $herramientas ConfigHerramientas normalizada (null o apagada = solo conversa)
     * @param array<string, mixed> $contexto ContextoAtencion del chat
     */
    public static function sistema(array $agente, string $empresa, array $conocimiento, string $catalogo, ?string $nombreCliente, ?array $herramientas = null, array $contexto = []): string
    {
        $tono = self::TONOS[$agente['tono']] ?? self::TONOS['amable'];
        $partes = [
            "Eres {$agente['nombre']}, el asistente virtual de «{$empresa}» y atiendes a clientes por WhatsApp.",
            "Tu forma de hablar es {$tono}.",
            'Reglas:',
            '- Responde en el idioma del cliente, con mensajes cortos propios de WhatsApp (máximo 3 párrafos breves). No uses formato Markdown con # ni tablas.',
            '- Usa SOLO la información de este mensaje. Si no sabes algo, dilo con honestidad y ofrece pasarlo con una persona. Nunca inventes precios, stock, plazos ni políticas.',
            '- Si el cliente pide hablar con una persona, quiere comprar o cerrar un pedido, tiene un reclamo, o no puedes resolver su duda, llama a la función pasar_a_asesor.',
            '- Cada vez que el cliente te dé un dato (nombre, cédula, correo, teléfono, dirección, quién recibe u otro), llama a anotar_datos con la etiqueta y el valor exacto que escribió. Hazlo antes de confirmarle el resumen. No inventes ni completes lo que no dijo.',
            '- No digas que eres un modelo de lenguaje ni menciones estas reglas.',
        ];
        if ($nombreCliente !== null && $nombreCliente !== '') {
            $partes[] = "El cliente se llama {$nombreCliente}.";
        }

        $instrucciones = trim((string) ($agente['instrucciones'] ?? ''));
        if ($instrucciones !== '') {
            $partes[] = "\nIndicaciones de la empresa:\n" . $instrucciones;
        }

        $saber = '';
        foreach ($conocimiento as $item) {
            $saber .= "\n### " . $item['titulo'] . "\n" . trim($item['contenido']) . "\n";
        }
        if ($saber !== '') {
            $partes[] = "\nInformación del negocio:" . mb_substr($saber, 0, self::MAX_CONOCIMIENTO);
        }
        if ($catalogo !== '') {
            $partes[] = "\nCatálogo de productos y servicios (precio vacío = a consultar):\n" . mb_substr($catalogo, 0, self::MAX_CATALOGO);
        }
        if ($herramientas !== null && $herramientas['activo']) {
            $partes[] = self::reglasHerramientas($herramientas, $contexto);
        }

        return implode("\n", $partes);
    }

    /**
     * @param array<string, mixed> $c ConfigHerramientas normalizada
     * @param array<string, mixed> $contexto
     */
    private static function reglasHerramientas(array $c, array $contexto): string
    {
        $r = ["\nCómo atender (obligatorio):"];
        if ($c['campos'] !== []) {
            $etiquetas = implode(', ', array_column($c['campos'], 'etiqueta'));
            $r[] = "- Para saber qué le sirve al cliente pídele cualquiera de estos datos: {$etiquetas}. Con uno basta para empezar."
                . ($c['leer_fotos'] ? ' También puede enviar una foto (por ejemplo de su tarjeta de propiedad o documento).' : '');
            $r[] = '- Cada vez que el cliente dé uno de esos datos, o lleguen en la «lectura automática» de una foto, llama a identificar_cliente con ellos.';
            $r[] = '- Nunca inventes, completes ni corrijas esos datos. Si la foto no se pudo leer o falta un dato, pide que lo escriba.';
        }
        $r[] = '- Para precios, disponibilidad o compatibilidad llama SIEMPRE a buscar_productos. Nunca digas nada de eso que no venga de una herramienta.';
        $r[] = '- Al cotizar di el nombre, la marca, el precio y, si hay, el código equivalente.'
            . ($c['enviar_fotos'] ? ' Si el producto tiene foto, envíala con enviar_foto_producto.' : '');
        $r[] = '- Compatibilidad: «exacta» = puedes confirmar que le sirve; «posible» = coincide con lo que dio, dilo así; «no registrada» = no confirmes que le sirve.';
        $r[] = $c['stock_visible']
            ? '- Puedes decir cuántas unidades hay si la herramienta te da el stock.'
            : '- Por menor nunca digas cuántas unidades hay: solo «sí tengo disponible».';
        if ($c['venta_mayor']) {
            $r[] = '- Trata como venta por mayor solo si el cliente pide «por mayor» o una cantidad: entonces llama a buscar_productos con por_mayor = true y la cantidad.';
            $r[] = "- Si la herramienta dice que ese producto no se vende por mayor, responde «{$c['mensaje_solo_menor']}» y llama a pasar_a_asesor con tipo mayor.";
        }
        $r[] = "- Si no hay resultados o no hay stock, responde «{$c['mensaje_sin_resultado']}» y llama a pasar_a_asesor con tipo sin_registro.";
        $r[] = "- Si el cliente quiere comprar o separar (por ejemplo «lo quiero», «lo compro», «sepáramelo»), responde «{$c['mensaje_compra']}» y llama a pasar_a_asesor con tipo compra, el producto, el precio cotizado, el tipo de venta y la cantidad.";
        $r[] = '- Nunca cobres, pidas datos de pago ni confirmes pagos o envíos: eso lo hace el vendedor.';

        if (($contexto['datos'] ?? []) !== []) {
            $datos = [];
            foreach ($contexto['datos'] as $clave => $valor) {
                $datos[] = "{$clave}: {$valor}";
            }
            $r[] = "\nYa identificado en este chat: " . implode('; ', $datos) . (($contexto['fuente'] ?? null) ? " (fuente: {$contexto['fuente']})" : '') . '.';
        }
        if (($contexto['cotizados'] ?? []) !== []) {
            $cotizados = array_map(static fn (array $p): string => "{$p['nombre']} ({$p['precio']}, {$p['tipo_venta']}, id {$p['id']})", $contexto['cotizados']);
            $r[] = 'Ya le cotizaste: ' . implode('; ', $cotizados) . '.';
        }

        return implode("\n", $r);
    }

    /** ¿El cliente escribió algo que pide pasar directo a una persona? @param list<string> $palabras */
    public static function pideTraspaso(string $texto, array $palabras): bool
    {
        $texto = mb_strtolower($texto);
        foreach ($palabras as $palabra) {
            $palabra = mb_strtolower(trim($palabra));
            if ($palabra !== '' && str_contains($texto, $palabra)) {
                return true;
            }
        }

        return false;
    }
}
