<?php

namespace Belly\AgenteIa\Domain;

/** Un proveedor de IA que contesta una conversación. Los errores se lanzan como DomainException con un texto entendible. */
interface ModeloLenguaje
{
    /**
     * Un paso de la conversación: el modelo contesta con texto o pide usar herramientas.
     *
     * @param list<array<string, mixed>> $mensajes formato chat (system, user, assistant, tool)
     * @param list<array<string, mixed>> $herramientas definiciones de funciones
     * @return array{texto: ?string, llamadas: list<array{id: string, nombre: string, argumentos: array<string, mixed>}>, mensaje: array<string, mixed>}
     *         mensaje = lo que respondió el asistente tal cual, para devolverlo en el siguiente paso
     */
    public function conversar(string $apiKey, string $modelo, array $mensajes, float $temperatura, array $herramientas): array;

    /**
     * Lee datos de una foto (tarjeta de propiedad, etiqueta, documento…).
     *
     * @param array<string, string> $campos clave => qué es (p. ej. placa => «Placa del vehículo»)
     * @return array<string, ?string> clave => valor leído, null si no se ve con claridad
     */
    public function leerImagen(string $apiKey, string $modelo, string $imagenDataUrl, array $campos): array;

    /** Comprueba que la llave funcione. */
    public function verificar(string $apiKey): void;
}
