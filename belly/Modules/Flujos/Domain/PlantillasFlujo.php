<?php

namespace Belly\Flujos\Domain;

/**
 * Flujos listos para copiar. Sirven para cualquier negocio: los textos se editan después.
 * Cada plantilla pasa el ValidadorFlujo sin errores (lo comprueba `belly:combinaciones`).
 */
final class PlantillasFlujo
{
    public const CATEGORIAS = [
        'ventas' => 'Ventas',
        'atencion' => 'Atención',
        'citas' => 'Citas y reservas',
        'ia' => 'Con asistente IA',
    ];

    /** @return list<array{clave: string, nombre: string, descripcion: string, categoria: string, definicion: array}> */
    public static function todas(): array
    {
        return [
            self::ahorro(),
            self::bienvenidaMenu(),
            self::formularioContacto(),
            self::cotizacion(),
            self::preguntasFrecuentes(),
            self::fueraDeHorario(),
            self::seguimiento(),
            self::sinRespuesta(),
            self::reservarCita(),
            self::filtroIa(),
            self::iaOPersona(),
            self::horarioConIa(),
        ];
    }

    /** @return array{clave: string, nombre: string, descripcion: string, categoria: string, definicion: array}|null */
    public static function buscar(string $clave): ?array
    {
        foreach (self::todas() as $plantilla) {
            if ($plantilla['clave'] === $clave) {
                return $plantilla;
            }
        }

        return null;
    }

    private static function ahorro(): array
    {
        return self::plantilla('ahorro', 'Un toque y pasa a una persona', 'ventas',
            'Un mensaje con botones y pasa a tu equipo. Gasta 1 o 2 envíos: ideal en modo ahorro.',
            [
                self::nodo('menu', TiposNodo::BOTONES, 1, 1, [
                    'texto' => '¡Hola {{nombre}}! 👋 ¿En qué te ayudamos?',
                    'botones' => [
                        ['id' => 'compra', 'titulo' => 'Quiero comprar'],
                        ['id' => 'soporte', 'titulo' => 'Necesito soporte'],
                        ['id' => 'otra', 'titulo' => 'Otra consulta'],
                    ],
                ]),
                self::nodo('asesor', TiposNodo::ASESOR, 1, 2, self::asesor('{{asesor}} te escribe en un momento. 🙌')),
            ],
            [
                ['inicio', 'siguiente', 'menu'],
                ['menu', 'compra', 'asesor'],
                ['menu', 'soporte', 'asesor'],
                ['menu', 'otra', 'asesor'],
                ['menu', 'otro', 'asesor'],
            ]);
    }

    private static function sinRespuesta(): array
    {
        return self::plantilla('sin_respuesta', 'Recordatorio si no responde', 'atencion',
            'Ofrece el catálogo con botones. Si el cliente no contesta en 30 minutos, le recuerda y lo pasa a tu equipo.',
            [
                self::nodo('oferta', TiposNodo::BOTONES, 1, 1, [
                    'texto' => '¡Hola {{nombre}}! 👋 ¿Te envío nuestro catálogo?',
                    'botones' => [['id' => 'si', 'titulo' => 'Sí, envíalo'], ['id' => 'no', 'titulo' => 'Ahora no']],
                    'timeout_min' => 30,
                ]),
                self::nodo('catalogo', TiposNodo::MENSAJE, 0, 2, ['texto' => 'Aquí tienes nuestro catálogo 📄 (pega aquí tu enlace)', 'media' => 'ninguno']),
                self::nodo('despedida', TiposNodo::FIN, 1, 2, ['texto' => 'Sin problema 😊 Aquí estamos cuando nos necesites.']),
                self::nodo('recuerda', TiposNodo::MENSAJE, 2, 2, ['texto' => 'Hola {{nombre}}, ¿pudiste ver nuestro mensaje? Estamos para ayudarte 🙌', 'media' => 'ninguno']),
                self::nodo('asesor', TiposNodo::ASESOR, 1, 3, self::asesor('{{asesor}} te escribe para resolver tus dudas.')),
            ],
            [
                ['inicio', 'siguiente', 'oferta'],
                ['oferta', 'si', 'catalogo'],
                ['oferta', 'no', 'despedida'],
                ['oferta', 'otro', 'asesor'],
                ['oferta', 'sin_respuesta', 'recuerda'],
                ['catalogo', 'siguiente', 'asesor'],
                ['recuerda', 'siguiente', 'asesor'],
            ]);
    }

    private static function bienvenidaMenu(): array
    {
        return self::plantilla('bienvenida_menu', 'Bienvenida con menú', 'ventas',
            'Saluda con tres botones: ver productos, pedir precio o hablar con alguien. Anota qué producto busca antes de pasarlo.',
            [
                self::nodo('menu', TiposNodo::BOTONES, 0, 1, [
                    'texto' => '¡Hola {{nombre}}! 👋 Gracias por escribirnos. ¿Qué necesitas?',
                    'botones' => [
                        ['id' => 'ver', 'titulo' => 'Ver productos'],
                        ['id' => 'precio', 'titulo' => 'Saber un precio'],
                        ['id' => 'persona', 'titulo' => 'Hablar con alguien'],
                    ],
                ]),
                self::nodo('que', TiposNodo::PREGUNTA, 0, 2, ['texto' => '¡Genial! ¿Qué producto te interesa?', 'variable' => 'producto', 'validacion' => 'texto']),
                self::nodo('cual', TiposNodo::PREGUNTA, 1, 2, ['texto' => '¿De qué producto quieres el precio?', 'variable' => 'producto', 'validacion' => 'texto']),
                self::nodo('asesor', TiposNodo::ASESOR, 1, 3, self::asesor('Perfecto. Te paso con {{asesor}} para ayudarte con {{producto}}. 🙌')),
                self::nodo('directo', TiposNodo::ASESOR, 2, 2, self::asesor('Te paso con {{asesor}}, en breve te atiende. 🙌')),
            ],
            [
                ['inicio', 'siguiente', 'menu'],
                ['menu', 'ver', 'que'],
                ['menu', 'precio', 'cual'],
                ['menu', 'persona', 'directo'],
                ['menu', 'otro', 'directo'],
                ['que', 'siguiente', 'asesor'],
                ['cual', 'siguiente', 'asesor'],
            ]);
    }

    private static function formularioContacto(): array
    {
        return self::plantilla('formulario_contacto', 'Formulario de contacto', 'ventas',
            'Pide nombre, celular y consulta en un solo mensaje, marca al contacto como tibio y lo pasa a tu equipo.',
            [
                self::nodo('form', TiposNodo::FORMULARIO, 0, 1, [
                    'texto' => '¡Hola {{nombre}}! Para atenderte mejor, responde todo en un solo mensaje:',
                    'variable' => 'formulario',
                    'campos' => [
                        ['id' => 'c1', 'etiqueta' => 'Nombre', 'variable' => 'nombre_form'],
                        ['id' => 'c2', 'etiqueta' => 'Celular', 'variable' => 'celular_form'],
                        ['id' => 'c3', 'etiqueta' => 'Consulta', 'variable' => 'consulta'],
                    ],
                ]),
                self::nodo('interes', TiposNodo::TEMPERATURA, 0, 2, ['valor' => 'tibio']),
                self::nodo('asesor', TiposNodo::ASESOR, 0, 3, self::asesor('Gracias, {{nombre_form}}. {{asesor}} revisa tu consulta y te responde en breve.')),
            ],
            [
                ['inicio', 'siguiente', 'form'],
                ['form', 'siguiente', 'interes'],
                ['interes', 'siguiente', 'asesor'],
            ]);
    }

    private static function cotizacion(): array
    {
        return self::plantilla('cotizacion', 'Cotización rápida', 'ventas',
            'Pregunta qué producto y cuántas unidades, marca al contacto como caliente y lo pasa a quien cotiza.',
            [
                self::nodo('producto', TiposNodo::PREGUNTA, 0, 1, ['texto' => '¡Hola {{nombre}}! ¿Qué producto quieres cotizar?', 'variable' => 'producto', 'validacion' => 'texto']),
                self::nodo('cantidad', TiposNodo::PREGUNTA, 0, 2, ['texto' => '¿Cuántas unidades necesitas?', 'variable' => 'cantidad', 'validacion' => 'numero', 'error' => 'Escríbelo solo con números, por ejemplo 10.']),
                self::nodo('interes', TiposNodo::TEMPERATURA, 0, 3, ['valor' => 'caliente']),
                self::nodo('asesor', TiposNodo::ASESOR, 0, 4, self::asesor('Listo: {{cantidad}} de {{producto}}. {{asesor}} te envía la cotización en breve.')),
            ],
            [
                ['inicio', 'siguiente', 'producto'],
                ['producto', 'siguiente', 'cantidad'],
                ['cantidad', 'siguiente', 'interes'],
                ['interes', 'siguiente', 'asesor'],
            ]);
    }

    private static function preguntasFrecuentes(): array
    {
        $respuestas = [
            'horario' => ['Horarios', 'Atendemos de lunes a sábado de 9:00 a 18:00.'],
            'ubicacion' => ['Ubicación', 'Estamos en [escribe tu dirección]. Te esperamos.'],
            'envios' => ['Envíos', 'Hacemos envíos a todo el país. El costo depende de la zona.'],
            'pagos' => ['Formas de pago', 'Aceptamos transferencia, tarjeta y pago contra entrega.'],
        ];
        $nodos = [
            self::nodo('menu', TiposNodo::LISTA, 1, 1, [
                'texto' => '¡Hola {{nombre}}! ¿Sobre qué tienes dudas?',
                'boton' => 'Ver temas',
                'opciones' => [
                    ...array_map(static fn (string $id, array $r): array => ['id' => $id, 'titulo' => $r[0], 'descripcion' => ''], array_keys($respuestas), $respuestas),
                    ['id' => 'persona', 'titulo' => 'Hablar con alguien', 'descripcion' => ''],
                ],
            ]),
            self::nodo('mas', TiposNodo::BOTONES, 1, 3, [
                'texto' => '¿Te ayudo con algo más?',
                'botones' => [['id' => 'si', 'titulo' => 'Sí, otra duda'], ['id' => 'no', 'titulo' => 'No, gracias']],
            ]),
            self::nodo('asesor', TiposNodo::ASESOR, 2, 4, self::asesor('Te paso con {{asesor}}, en breve te atiende. 🙌')),
            self::nodo('fin', TiposNodo::FIN, 0, 4, ['texto' => '¡Gracias por escribirnos! 💚']),
        ];
        $conexiones = [['inicio', 'siguiente', 'menu'], ['menu', 'persona', 'asesor'], ['menu', 'otro', 'asesor'], ['mas', 'si', 'asesor'], ['mas', 'no', 'fin'], ['mas', 'otro', 'asesor']];
        $columna = 0;
        foreach ($respuestas as $id => [, $texto]) {
            $nodos[] = self::nodo('r_' . $id, TiposNodo::MENSAJE, $columna++, 2, ['texto' => $texto . ' (Edita este texto)', 'media' => 'ninguno']);
            $conexiones[] = ['menu', $id, 'r_' . $id];
            $conexiones[] = ['r_' . $id, 'siguiente', 'mas'];
        }

        return self::plantilla('preguntas_frecuentes', 'Preguntas frecuentes', 'atencion',
            'Un menú con horarios, ubicación, envíos y pagos. Responde solo y, si hace falta, pasa a una persona.', $nodos, $conexiones);
    }

    private static function fueraDeHorario(): array
    {
        return self::plantilla('fuera_de_horario', 'Fuera de horario', 'atencion',
            'En turno pasa directo a tu equipo. Fuera de turno avisa, anota la consulta y la deja lista para el día siguiente.',
            [
                self::nodo('turno', TiposNodo::HORARIO, 1, 1, []),
                self::nodo('asesor', TiposNodo::ASESOR, 0, 2, self::asesor('¡Hola {{nombre}}! Te atiende {{asesor}} en un momento. 🙌')),
                self::nodo('cerrado', TiposNodo::PREGUNTA, 2, 2, [
                    'texto' => '¡Hola {{nombre}}! Ahora estamos fuera de horario. Cuéntanos qué necesitas y te respondemos apenas abramos.',
                    'variable' => 'consulta',
                    'validacion' => 'texto',
                ]),
                self::nodo('anotado', TiposNodo::FIN, 2, 3, ['texto' => 'Listo, ya lo anotamos. Te escribimos en nuestro próximo horario de atención. 💚']),
            ],
            [
                ['inicio', 'siguiente', 'turno'],
                ['turno', 'abierto', 'asesor'],
                ['turno', 'cerrado', 'cerrado'],
                ['cerrado', 'siguiente', 'anotado'],
            ]);
    }

    private static function seguimiento(): array
    {
        return self::plantilla('seguimiento', 'Te escribimos más tarde', 'atencion',
            'Si el cliente prefiere más tarde, el bot le vuelve a escribir a las 3 horas y lo pasa a tu equipo.',
            [
                self::nodo('cuando', TiposNodo::BOTONES, 1, 1, [
                    'texto' => '¡Hola {{nombre}}! ¿Te atendemos ahora o prefieres que te escribamos más tarde?',
                    'botones' => [['id' => 'ahora', 'titulo' => 'Ahora'], ['id' => 'luego', 'titulo' => 'Más tarde']],
                ]),
                self::nodo('recordar', TiposNodo::PROGRAMADO, 2, 2, [
                    'cuando' => 'despues',
                    'cantidad' => 3,
                    'unidad' => 'horas',
                    'texto' => 'Hola {{nombre}}, te escribimos como quedamos. ¿Seguimos?',
                    'media' => 'ninguno',
                ]),
                self::nodo('asesor', TiposNodo::ASESOR, 1, 3, self::asesor('Te paso con {{asesor}}, en breve te atiende. 🙌')),
            ],
            [
                ['inicio', 'siguiente', 'cuando'],
                ['cuando', 'ahora', 'asesor'],
                ['cuando', 'otro', 'asesor'],
                ['cuando', 'luego', 'recordar'],
                ['recordar', 'siguiente', 'asesor'],
            ]);
    }

    private static function reservarCita(): array
    {
        return self::plantilla('reservar_cita', 'Reservar una cita', 'citas',
            'El cliente elige el servicio y la fecha que prefiere; tu equipo confirma la cita.',
            [
                self::nodo('servicio', TiposNodo::LISTA, 1, 1, [
                    'texto' => '¡Hola {{nombre}}! ¿Qué servicio quieres reservar?',
                    'boton' => 'Ver servicios',
                    'opciones' => [
                        ['id' => 's1', 'titulo' => 'Servicio 1', 'descripcion' => 'Edita el nombre de tus servicios'],
                        ['id' => 's2', 'titulo' => 'Servicio 2', 'descripcion' => ''],
                        ['id' => 's3', 'titulo' => 'Servicio 3', 'descripcion' => ''],
                    ],
                ]),
                self::nodo('fecha', TiposNodo::PREGUNTA, 1, 2, ['texto' => 'Perfecto. ¿Qué día y a qué hora te queda mejor?', 'variable' => 'fecha_preferida', 'validacion' => 'texto']),
                self::nodo('asesor', TiposNodo::ASESOR, 1, 3, self::asesor('Anotado: {{ultima_opcion}}, {{fecha_preferida}}. {{asesor}} te confirma la cita en breve. 📅')),
            ],
            [
                ['inicio', 'siguiente', 'servicio'],
                ['servicio', 's1', 'fecha'],
                ['servicio', 's2', 'fecha'],
                ['servicio', 's3', 'fecha'],
                ['servicio', 'otro', 'asesor'],
                ['fecha', 'siguiente', 'asesor'],
            ]);
    }

    private static function filtroIa(): array
    {
        return self::plantilla('filtro_ia', 'Pregunta y pasa a la IA', 'ia',
            'Saluda, pregunta qué busca y pasa al asistente IA, que responde con esa información.',
            [
                self::nodo('saludo', TiposNodo::MENSAJE, 0, 1, ['texto' => '¡Hola {{nombre}}! 👋 Gracias por escribirnos.', 'media' => 'ninguno']),
                self::nodo('busca', TiposNodo::PREGUNTA, 0, 2, ['texto' => 'Cuéntame, ¿qué estás buscando?', 'variable' => 'busca', 'validacion' => 'texto']),
                self::nodo('ia', TiposNodo::IA, 0, 3, ['texto' => '', 'id_agente' => null]),
            ],
            [
                ['inicio', 'siguiente', 'saludo'],
                ['saludo', 'siguiente', 'busca'],
                ['busca', 'siguiente', 'ia'],
            ]);
    }

    private static function iaOPersona(): array
    {
        return self::plantilla('ia_o_persona', 'Asistente o persona', 'ia',
            'El cliente elige: lo atiende el asistente IA al instante o una persona de tu equipo.',
            [
                self::nodo('elige', TiposNodo::BOTONES, 1, 1, [
                    'texto' => '¡Hola {{nombre}}! ¿Cómo prefieres que te atendamos?',
                    'botones' => [['id' => 'ia', 'titulo' => 'Asistente al toque'], ['id' => 'persona', 'titulo' => 'Una persona']],
                ]),
                self::nodo('ia', TiposNodo::IA, 0, 2, ['texto' => 'Perfecto, te atiende nuestro asistente. ¿En qué te ayudo?', 'id_agente' => null]),
                self::nodo('asesor', TiposNodo::ASESOR, 2, 2, self::asesor('Te paso con {{asesor}}, en breve te atiende. 🙌')),
            ],
            [
                ['inicio', 'siguiente', 'elige'],
                ['elige', 'ia', 'ia'],
                ['elige', 'persona', 'asesor'],
                ['elige', 'otro', 'ia'],
            ]);
    }

    private static function horarioConIa(): array
    {
        return self::plantilla('horario_con_ia', 'Fuera de horario con IA', 'ia',
            'En turno atiende tu equipo. Fuera de turno contesta el asistente IA, para no dejar a nadie esperando.',
            [
                self::nodo('turno', TiposNodo::HORARIO, 1, 1, []),
                self::nodo('asesor', TiposNodo::ASESOR, 0, 2, self::asesor('¡Hola {{nombre}}! Te atiende {{asesor}} en un momento. 🙌')),
                self::nodo('ia', TiposNodo::IA, 2, 2, ['texto' => 'Ahora estamos fuera de horario, pero nuestro asistente te ayuda enseguida.', 'id_agente' => null]),
            ],
            [
                ['inicio', 'siguiente', 'turno'],
                ['turno', 'abierto', 'asesor'],
                ['turno', 'cerrado', 'ia'],
            ]);
    }

    // ───────────── armado ─────────────

    /**
     * @param list<array> $nodos sin el inicio
     * @param list<array{0: string, 1: string, 2: string}> $flechas desde, salida, hacia
     */
    private static function plantilla(string $clave, string $nombre, string $categoria, string $descripcion, array $nodos, array $flechas): array
    {
        $conexiones = [];
        foreach ($flechas as $i => [$desde, $salida, $hacia]) {
            $conexiones[] = ['id' => 'c' . ($i + 1), 'desde' => $desde, 'salida' => $salida, 'hacia' => $hacia];
        }

        return [
            'clave' => $clave,
            'nombre' => $nombre,
            'descripcion' => $descripcion,
            'categoria' => $categoria,
            'definicion' => [
                'nodos' => [self::nodo('inicio', TiposNodo::INICIO, 1, 0, []), ...$nodos],
                'conexiones' => $conexiones,
            ],
        ];
    }

    private static function nodo(string $id, string $tipo, int $columna, int $fila, array $datos): array
    {
        return ['id' => $id, 'tipo' => $tipo, 'x' => $columna * 340, 'y' => $fila * 220, 'datos' => $datos];
    }

    private static function asesor(string $texto): array
    {
        return ['texto' => $texto, 'asignar' => Asignacion::MANTENER, 'asesor_id' => 0];
    }
}
