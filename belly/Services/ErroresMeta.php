<?php

namespace Belly\Services;

/**
 * Diccionario de errores de la Cloud API de WhatsApp (Meta).
 * Explica el código en español y cómo resolverlo, para plantillas, chats y envíos masivos.
 *
 * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes
 */
class ErroresMeta
{
    /**
     * @return array{codigo: string, titulo: string, motivo: string, solucion: string, aviso: string, conocido: bool}
     */
    public static function de(mixed $codigo, ?string $detalleMeta = null): array
    {
        $clave = self::normalizarCodigo($codigo);
        $entrada = self::CODIGOS[$clave] ?? null;
        if ($entrada === null && $clave !== '' && (int) $clave >= 200 && (int) $clave <= 299 && $clave !== '200') {
            $entrada = self::CODIGOS['200-299'] ?? null;
            $clave = $clave !== '' ? $clave : '200';
        }
        if ($entrada === null) {
            $detalle = self::limpiarDetalle($detalleMeta);
            $motivo = $detalle !== ''
                ? $detalle
                : 'WhatsApp (Meta) rechazó el mensaje y devolvió un código que aún no está en la lista.';

            return self::armar($clave !== '' ? $clave : '—', 'Error de WhatsApp', $motivo, self::SOLUCION_GENERICA, false);
        }

        $motivo = $entrada['motivo'];
        $detalle = self::limpiarDetalle($detalleMeta);
        if ($detalle !== '' && ! str_contains(mb_strtolower($motivo), mb_strtolower($detalle))) {
            $motivo .= ' Meta dijo: «' . $detalle . '».';
        }

        return self::armar($clave, $entrada['titulo'], $motivo, $entrada['solucion'], true);
    }

    /**
     * @param array<string, mixed>|null $respuesta
     * @return array{codigo: string, titulo: string, motivo: string, solucion: string, aviso: string, conocido: bool}
     */
    public static function deRespuestaGraph(?array $respuesta): array
    {
        $error = is_array($respuesta['error'] ?? null) ? $respuesta['error'] : [];
        $codigo = $error['code'] ?? $error['error_subcode'] ?? null;
        $detalle = $error['error_data']['details']
            ?? $error['error_user_msg']
            ?? $error['message']
            ?? null;

        if ($codigo === null || $codigo === '') {
            return self::deTexto(is_string($detalle) ? $detalle : json_encode($respuesta ?? [], JSON_UNESCAPED_UNICODE));
        }

        return self::de($codigo, is_string($detalle) ? $detalle : null);
    }

    /**
     * @param array<string, mixed> $status Webhook statuses[]
     * @return array{codigo: string, titulo: string, motivo: string, solucion: string, aviso: string, conocido: bool}
     */
    public static function deWebhook(array $status): array
    {
        $error = is_array($status['errors'][0] ?? null) ? $status['errors'][0] : [];
        $codigo = $error['code'] ?? null;
        $detalle = $error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? null;

        return self::de($codigo, is_string($detalle) ? $detalle : null);
    }

    /**
     * @return array{codigo: string, titulo: string, motivo: string, solucion: string, aviso: string, conocido: bool}|null
     */
    public static function deMensaje(mixed $codigo, int $idEstado = 0): ?array
    {
        $clave = self::normalizarCodigo($codigo);
        if ($clave === '' && $idEstado !== 5) {
            return null;
        }
        if ($clave === '') {
            return self::armar('—', 'No se entregó', 'WhatsApp no entregó este mensaje y no envió un código.', self::SOLUCION_GENERICA, false);
        }

        return self::de($clave);
    }

    /**
     * @return array{codigo: string, titulo: string, motivo: string, solucion: string, aviso: string, conocido: bool}
     */
    public static function deTexto(string $texto): array
    {
        $clave = self::extraerCodigo($texto);
        $detalle = null;
        if (preg_match('/"details"\s*:\s*"([^"]+)"/u', $texto, $m) === 1) {
            $detalle = stripcslashes($m[1]);
        } elseif (preg_match('/"message"\s*:\s*"([^"]+)"/u', $texto, $m) === 1) {
            $detalle = stripcslashes($m[1]);
        }

        if ($clave !== null) {
            return self::de($clave, $detalle);
        }

        $limpio = trim($texto);
        if ($limpio === '') {
            return self::armar('—', 'No se pudo enviar', 'WhatsApp no explicó el motivo.', self::SOLUCION_GENERICA, false);
        }

        return self::armar('—', 'Error de WhatsApp', mb_substr($limpio, 0, 400), self::SOLUCION_GENERICA, false);
    }

    public static function extraerCodigo(string $texto): ?string
    {
        if (preg_match('/\(#(\d+)\)/', $texto, $m) === 1) {
            return self::normalizarCodigo($m[1]);
        }
        if (preg_match('/"code"\s*:\s*"?(\d+)"?/', $texto, $m) === 1) {
            return self::normalizarCodigo($m[1]);
        }
        foreach (array_keys(self::CODIGOS) as $codigo) {
            if ($codigo === '' || ! ctype_digit($codigo)) {
                continue;
            }
            if (preg_match('/\b' . preg_quote($codigo, '/') . '\b/', $texto) === 1) {
                return $codigo;
            }
        }

        return null;
    }

    public static function aviso(mixed $codigo, ?string $detalleMeta = null): string
    {
        return self::de($codigo, $detalleMeta)['aviso'];
    }

    private static function normalizarCodigo(mixed $codigo): string
    {
        if (is_int($codigo) || is_float($codigo)) {
            return (string) (int) $codigo;
        }
        $texto = trim((string) $codigo);
        if ($texto === '' || ! preg_match('/^\d+$/', $texto)) {
            return '';
        }

        return (string) (int) $texto;
    }

    private static function limpiarDetalle(?string $detalle): string
    {
        $texto = trim((string) $detalle);
        if ($texto === '' || preg_match('/^(n\/a|unknown|error desconocido)$/i', $texto) === 1) {
            return '';
        }

        return mb_substr($texto, 0, 280);
    }

    /**
     * @return array{codigo: string, titulo: string, motivo: string, solucion: string, aviso: string, conocido: bool}
     */
    private static function armar(string $codigo, string $titulo, string $motivo, string $solucion, bool $conocido): array
    {
        $etiqueta = $codigo !== '' && $codigo !== '—' ? " ({$codigo})" : '';

        return [
            'codigo' => $codigo,
            'titulo' => $titulo,
            'motivo' => $motivo,
            'solucion' => $solucion,
            'aviso' => $titulo . $etiqueta . '. ' . $motivo,
            'conocido' => $conocido,
        ];
    }

    private const SOLUCION_GENERICA = 'Espera un minuto y vuelve a enviar. Si se trata de una plantilla, confirma que esté aprobada, en el idioma correcto y con todas las variables. Si sigue fallando, revisa el número de WhatsApp y la cuenta de Meta (Business Suite → WhatsApp).';

    /**
     * @var array<string, array{titulo: string, motivo: string, solucion: string}>
     */
    private const CODIGOS = [
        // Autorización
        '0' => [
            'titulo' => 'La sesión con Meta caducó',
            'motivo' => 'El token de acceso ya no vale: venció, lo invalidaron o alguien quitó el permiso a Belly.',
            'solucion' => 'En Belly entra a la conexión de WhatsApp y vuelve a vincular el número. En Meta, revisa que la app siga teniendo permiso sobre esa cuenta de WhatsApp Business.',
        ],
        '3' => [
            'titulo' => 'Falta un permiso de Meta',
            'motivo' => 'La app no tiene el permiso que pide esta acción (por ejemplo enviar mensajes o gestionar plantillas).',
            'solucion' => 'En Meta for Developers abre el depurador del token y confirma los permisos de WhatsApp. Vuelve a conectar el número en Belly si hace falta.',
        ],
        '10' => [
            'titulo' => 'Permiso denegado o retirado',
            'motivo' => 'Meta no deja usar esta función: el permiso no está dado, lo quitaron, o esta cuenta no es elegible.',
            'solucion' => 'Revisa en Meta que Belly tenga acceso a esa cuenta de WhatsApp. Si acabas de cambiar de proveedor, reconecta el número.',
        ],
        '190' => [
            'titulo' => 'El token de WhatsApp venció',
            'motivo' => 'La clave con la que Belly habla con Meta ya no es válida.',
            'solucion' => 'Vuelve a conectar el número en Belly (Integración de WhatsApp). Hasta que el token sea nuevo, no saldrá ningún mensaje.',
        ],
        '200' => [
            'titulo' => 'Falta el token de acceso',
            'motivo' => 'La petición a Meta salió sin una clave válida.',
            'solucion' => 'Reconecta WhatsApp en Belly y no borres el token. Si el número se desvinculó, vuelve a vincularlo.',
        ],
        '200-299' => [
            'titulo' => 'Sin permiso para esta acción',
            'motivo' => 'Meta rechazó la petición porque falta un permiso o lo quitaron (códigos 200 a 299).',
            'solucion' => 'En el depurador de tokens de Meta confirma los permisos de WhatsApp y vuelve a conectar el número en Belly.',
        ],

        // Integridad / política
        '368' => [
            'titulo' => 'Cuenta de WhatsApp restringida',
            'motivo' => 'Meta bloqueó o limitó esta cuenta de WhatsApp Business por una infracción de sus políticas.',
            'solucion' => 'Entra a Meta Business Suite → Calidad de la cuenta, lee el aviso y apela si hace falta. Mientras esté restringida no se pueden enviar mensajes.',
        ],
        '130497' => [
            'titulo' => 'No se puede escribir a ese país',
            'motivo' => 'Esta cuenta de WhatsApp no tiene permitido enviar mensajes a números de ese país, según la categoría del negocio.',
            'solucion' => 'Revisa la política de mensajería de WhatsApp Business para tu rubro. No reintentes a números de países no permitidos.',
        ],
        '131031' => [
            'titulo' => 'Cuenta bloqueada o PIN incorrecto',
            'motivo' => 'La cuenta está restringida por política, o el PIN de verificación en dos pasos no coincide.',
            'solucion' => 'Revisa Calidad de la cuenta en Meta. Si pedían el PIN de dos pasos, confírmalo; para resetearlo desactiva la verificación en dos pasos y pon uno nuevo.',
        ],

        // Límites
        '4' => [
            'titulo' => 'Demasiadas peticiones a Meta',
            'motivo' => 'La app llegó al tope de llamadas a la API de Meta.',
            'solucion' => 'Espera unos minutos y baja el ritmo (sobre todo en envíos masivos). Luego reintenta.',
        ],
        '80007' => [
            'titulo' => 'Tope de la cuenta de WhatsApp',
            'motivo' => 'Esta cuenta de WhatsApp Business llegó a su límite de peticiones.',
            'solucion' => 'Pausa los envíos masivos unos minutos. Si pasa seguido, reduce la velocidad o pide más capacidad en Meta.',
        ],
        '130429' => [
            'titulo' => 'Se alcanzó el ritmo máximo de envíos',
            'motivo' => 'Este número ya no puede mandar más mensajes por segundo (límite de throughput de Cloud API).',
            'solucion' => 'Espera y reintenta más despacio. En un masivo, Belly debería espaciar; no dispares varios envíos a la vez.',
        ],
        '131048' => [
            'titulo' => 'Límite por spam o baja calidad',
            'motivo' => 'Meta cortó los envíos porque muchos mensajes anteriores se bloquearon o se marcaron como spam.',
            'solucion' => 'En WhatsApp Manager mira la calidad del número. Deja de mandar plantillas que la gente no abre o marca como spam. Cuando la calidad suba, el límite se suelta.',
        ],
        '131056' => [
            'titulo' => 'Demasiados mensajes a la misma persona',
            'motivo' => 'Le escribiste a este número demasiadas veces en poco tiempo (límite por pareja de números).',
            'solucion' => 'Espera unos minutos antes de volver a escribirle a ESA persona. Puedes seguir enviando a otros números.',
        ],
        '131064' => [
            'titulo' => 'Tope por mala clasificación de plantillas',
            'motivo' => 'Meta limitó la cuenta porque se enviaron plantillas mal categorizadas (por ejemplo marketing disfrazado de utilidad).',
            'solucion' => 'Revisa la categoría de cada plantilla en WhatsApp Manager. Corrige las que estén mal. El bloqueo se levanta solo al terminar el periodo de sanción.',
        ],
        '133016' => [
            'titulo' => 'Demasiados intentos de registrar el número',
            'motivo' => 'Se intentó registrar o dar de baja este número demasiadas veces seguidas y Meta lo bloqueó un rato.',
            'solucion' => 'Espera a que se desbloquee (suele ser horas) y no repitas el registro. Luego vuelve a intentarlo una sola vez.',
        ],

        // Otros / envío
        '1' => [
            'titulo' => 'Petición inválida o falla de Meta',
            'motivo' => 'El pedido a WhatsApp no está bien armado, o los servidores de Meta fallaron.',
            'solucion' => 'Revisa https://metastatus.com. Si Meta está bien, espera un minuto y reintenta. Si es una plantilla, confirma nombre, idioma y variables.',
        ],
        '2' => [
            'titulo' => 'WhatsApp está saturado',
            'motivo' => 'Los servidores de Meta están caídos o sobrecargados.',
            'solucion' => 'Mira el estado de WhatsApp Business Platform y reintenta en unos minutos. No hace falta cambiar la plantilla.',
        ],
        '33' => [
            'titulo' => 'Ese número de WhatsApp ya no existe',
            'motivo' => 'El número de empresa que Belly está usando fue borrado en Meta.',
            'solucion' => 'En Belly abre la integración de WhatsApp y conecta un número vigente. El ID del número viejo ya no sirve.',
        ],
        '100' => [
            'titulo' => 'Un dato de la plantilla o del mensaje no vale',
            'motivo' => 'Algún campo va mal escrito, falta, es demasiado largo o no coincide con lo que Meta espera (muy habitual en plantillas: idioma, variables, imagen del encabezado).',
            'solucion' => 'Si es plantilla: usa el nombre y el idioma exactos (es no es lo mismo que es_MX), completa todas las variables y, si tiene foto, que el archivo sea el que Meta aprobó. Si el error dice que debe ser plantilla, no mandes texto libre.',
        ],
        '130403' => [
            'titulo' => 'Tu negocio bloqueó a esta persona',
            'motivo' => 'Ese contacto está bloqueado en WhatsApp Business, así que el mensaje no puede llegar.',
            'solucion' => 'Desbloquéalo en WhatsApp (o en la lista de bloqueados de Meta) y recién ahí vuelve a escribirle. No reintentes mientras siga bloqueado.',
        ],
        '130472' => [
            'titulo' => 'No formó parte de un experimento de Meta',
            'motivo' => 'Meta está probando mensajes de marketing y este envío quedó fuera del experimento.',
            'solucion' => 'No es un error de tu cuenta. Prueba más tarde o con otra plantilla de marketing. No hace falta cambiar la facturación.',
        ],
        '131000' => [
            'titulo' => 'Error desconocido de WhatsApp',
            'motivo' => 'Meta no pudo enviar y no dio una causa clara.',
            'solucion' => 'Reintenta en unos minutos. Si es siempre el mismo chat o la misma plantilla, prueba otra plantilla o otro número. Si sigue, hay que abrir un ticket en el soporte de Meta.',
        ],
        '131005' => [
            'titulo' => 'Sin permiso para enviar',
            'motivo' => 'El token no tiene permiso de mensajería sobre este número.',
            'solucion' => 'Vuelve a conectar el número en Belly y confirma en Meta que la app tiene whatsapp_business_messaging.',
        ],
        '131008' => [
            'titulo' => 'Falta un dato obligatorio',
            'motivo' => 'A la petición le falta un campo que Meta exige (nombre de plantilla, idioma, destinatario, etc.).',
            'solucion' => 'Elige de nuevo la plantilla en Belly, completa todas las variables y asegúrate de que el cliente tenga teléfono de WhatsApp.',
        ],
        '131009' => [
            'titulo' => 'Un valor no es válido',
            'motivo' => 'Algún dato (idioma, variable, ID de imagen, botón) no tiene el formato que Meta espera. En marketing a veces el anuncio aún no terminó de sincronizarse.',
            'solucion' => 'Revisa las variables (sin dejarlas vacías). Si la plantilla es nueva, espera 10 minutos y reintenta. Confirma el idioma exacto de la plantilla.',
        ],
        '131016' => [
            'titulo' => 'Servicio de WhatsApp no disponible',
            'motivo' => 'Un servicio interno de Meta está caído un rato.',
            'solucion' => 'Espera y reintenta. No cambies la plantilla; es un corte temporal.',
        ],
        '131021' => [
            'titulo' => 'Te estás escribiendo a ti mismo',
            'motivo' => 'El número de destino es el mismo que el de la empresa.',
            'solucion' => 'Usa otro celular para probar. WhatsApp no entrega mensajes al mismo número que envía.',
        ],
        '131026' => [
            'titulo' => 'Ese número no puede recibir el mensaje',
            'motivo' => 'El destinatario no tiene WhatsApp, no aceptó las políticas nuevas, o usa una versión muy vieja de la app. También pasa si el número está mal (falta el código de país).',
            'solucion' => 'Confirma el número con código de país. Pídele por otro medio que te escriba primero, que acepte las condiciones en Ajustes de WhatsApp y que actualice la app. No reintentes en bucle: si no tiene WhatsApp, nunca llegará.',
        ],
        '131030' => [
            'titulo' => 'Ese número no está en la lista de prueba',
            'motivo' => 'La cuenta de Meta aún está en modo prueba y solo puede escribir a números agregados como destinatarios de prueba.',
            'solucion' => 'En Meta for Developers → WhatsApp → API Setup, agrega ese teléfono a la lista de prueba, o pasa la cuenta a producción (cuenta de WhatsApp Business verificada).',
        ],
        '131035' => [
            'titulo' => 'El aviso de Meta se perdió',
            'motivo' => 'El webhook no se pudo entregar a tiempo (número sin almacenamiento). El evento ya no se puede recuperar.',
            'solucion' => 'No es el mensaje al cliente: es un aviso interno. Mantén Belly en línea. El mensaje original hay que reenviarlo si no llegó.',
        ],
        '131036' => [
            'titulo' => 'No se entregó a tiempo en el celular',
            'motivo' => 'El teléfono del cliente no descifró el mensaje dentro de la hora de reintento de Meta.',
            'solucion' => 'Vuelve a enviar. Pídele que abra WhatsApp con internet. Si sigue, prueba una plantilla.',
        ],
        '131037' => [
            'titulo' => 'El número de prueba no tiene nombre aprobado',
            'motivo' => 'El número 555 de prueba de Meta no tiene nombre para mostrar aprobado.',
            'solucion' => 'En WhatsApp Manager pide o cambia el nombre del número y espera la aprobación.',
        ],
        '131042' => [
            'titulo' => 'Problema de facturación en Meta',
            'motivo' => 'WhatsApp aceptó el envío (por eso ves la plantilla en el chat) pero no lo entregó porque no pudo cobrarlo. Suele ser: no hay método de pago en la cuenta de WhatsApp Business, la línea de crédito está vencida o inactiva, faltan la moneda o la zona horaria, o la cuenta está suspendida o borrada.',
            'solucion' => 'Entra a Meta Business Suite → Configuración → WhatsApp → Facturación (o «Billing»). Agrega una tarjeta o método de pago vigente, confirma moneda y zona horaria, y que la cuenta no esté suspendida. Cuando Meta cobre bien, vuelve a enviar esta plantilla. Mientras la facturación falle, ningún mensaje de plantilla (ni de pago) va a llegar.',
        ],
        '131045' => [
            'titulo' => 'El número no está registrado',
            'motivo' => 'Ese teléfono de empresa no está registrado en la plataforma de WhatsApp Business.',
            'solucion' => 'Termina el registro del número en Meta (código de verificación) y luego reconéctalo en Belly.',
        ],
        '131047' => [
            'titulo' => 'Se cerró la ventana de 24 horas',
            'motivo' => 'Pasaron más de 24 horas desde el último mensaje del cliente. En ese caso WhatsApp solo deja enviar una plantilla aprobada, no texto libre.',
            'solucion' => 'No reintentes el texto. En el chat pulsa Plantilla, elige una aprobada (utilidad o la de bienvenida) y envíala. Cuando el cliente responda, se reabre la ventana de 24 horas.',
        ],
        '131049' => [
            'titulo' => 'Meta no lo entregó para no saturar',
            'motivo' => 'Es un mensaje de marketing y Meta lo retuvo para cuidar la experiencia de esa persona (límite por usuario). Reintentar no garantiza nada.',
            'solucion' => 'Espera al menos 24 horas. No le mandes más promociones seguidas. Mejora la calidad de la plantilla (que la abran y no la marquen como spam). Segmenta mejor a quién le escribes.',
        ],
        '131050' => [
            'titulo' => 'Esa persona silenció el marketing',
            'motivo' => 'El cliente pidió dejar de recibir plantillas de marketing de tu negocio en WhatsApp.',
            'solucion' => 'No vuelvas a enviarle marketing. Sí puedes escribirle utilidad o responderle si él te escribe. En Meta puedes suscribirte al webhook user_preferences para enterarte si vuelve a aceptarlo.',
        ],
        '131051' => [
            'titulo' => 'Tipo de mensaje no soportado',
            'motivo' => 'Se intentó mandar un tipo que Cloud API no acepta (o el JSON no corresponde al tipo).',
            'solucion' => 'Usa texto, imagen, documento, audio, video, ubicación o plantilla. Si es una plantilla, envíala desde el diálogo de plantillas, no como texto.',
        ],
        '131052' => [
            'titulo' => 'No se pudo bajar el archivo del cliente',
            'motivo' => 'El cliente mandó una foto, audio o documento y Meta no dejó descargarlo.',
            'solucion' => 'Pídele que te lo reenvíe por WhatsApp o por otro medio. No es un error de tu plantilla.',
        ],
        '131053' => [
            'titulo' => 'No se pudo subir el archivo',
            'motivo' => 'La imagen, el video o el documento de la plantilla (o del mensaje) no es un formato que WhatsApp acepte, pesa de más o se rompió al subirlo.',
            'solucion' => 'Usa JPG/PNG para fotos, MP4 para video, PDF para documentos, dentro de los pesos que permite Meta. En plantillas con encabezado de imagen, vuelve a subir el archivo de ejemplo en WhatsApp Manager y reintenta.',
        ],
        '131055' => [
            'titulo' => 'Esta vía solo admite marketing',
            'motivo' => 'Se usó la API de mensajes de marketing con una plantilla que no es de marketing (utilidad o autenticación).',
            'solucion' => 'Envía una plantilla de categoría Marketing, o manda esta plantilla por el envío normal de Belly (Cloud API).',
        ],
        '131057' => [
            'titulo' => 'La cuenta está en mantenimiento',
            'motivo' => 'Meta puso la cuenta en mantenimiento (a veces al subir el ritmo de envíos).',
            'solucion' => 'Espera unos minutos y reintenta. No hace falta cambiar la plantilla.',
        ],
        '131061' => [
            'titulo' => 'Esta plantilla no se envía por Cloud API',
            'motivo' => 'La plantilla tiene precio máximo (bid) y Meta pide mandarla por la API de mensajes de marketing.',
            'solucion' => 'Usa una plantilla de utilidad o una de marketing sin precio máximo, o envíala desde la API de marketing de Meta.',
        ],
        '131062' => [
            'titulo' => 'Ese destinatario no admite este tipo de mensaje',
            'motivo' => 'Las plantillas de autenticación y el marketing con precio máximo no se pueden mandar al identificador interno (BSUID); hace falta el teléfono.',
            'solucion' => 'Asegúrate de que el cliente tenga número de WhatsApp guardado, no solo el ID interno, y reintenta.',
        ],
        '131063' => [
            'titulo' => 'El marketing está desactivado en Cloud API',
            'motivo' => 'En la cuenta de WhatsApp se apagó el envío de plantillas de marketing por Cloud API.',
            'solucion' => 'En Meta, pon disable_marketing_messages_on_cloud_api en false, o envía esa plantilla por la API de marketing. Mientras tanto usa plantillas de utilidad.',
        ],
        '131066' => [
            'titulo' => 'No se entregó por calidad o precio',
            'motivo' => 'Meta no entregó este marketing porque la plantilla tiene baja calidad o, si tiene precio máximo, el precio no alcanzó.',
            'solucion' => 'Mejora la plantilla (más lecturas, menos quejas) o sube el precio máximo. Aun así Meta no garantiza la entrega.',
        ],

        // Plantillas al enviar
        '132000' => [
            'titulo' => 'Las variables no coinciden con la plantilla',
            'motivo' => 'Mandaste más o menos datos de los que la plantilla tiene ({{1}}, {{2}}, foto de encabezado, etc.).',
            'solucion' => 'Abre la plantilla en Belly y completa exactamente las variables que pide, ni una más ni una menos. Si tiene foto, video o PDF en el encabezado, tiene que ir ese archivo.',
        ],
        '132001' => [
            'titulo' => 'La plantilla no existe o no está aprobada',
            'motivo' => 'No hay una plantilla con ese nombre en ese idioma, o aún no está en estado Aprobada (pendiente, rechazada o pausada). es no es lo mismo que es_MX o es_AR.',
            'solucion' => 'En WhatsApp Manager confirma el nombre exacto, el idioma y que el estado sea Aprobada. En Belly recarga la lista de plantillas y elige de nuevo la correcta.',
        ],
        '132005' => [
            'titulo' => 'El texto traducido es demasiado largo',
            'motivo' => 'Al rellenar las variables, el mensaje quedó más largo de lo que Meta permite.',
            'solucion' => 'Acorta el contenido de las variables. Si la plantilla misma es larga, edítala en Meta, espera la aprobación y vuelve a enviarla.',
        ],
        '132007' => [
            'titulo' => 'La plantilla incumple una política de WhatsApp',
            'motivo' => 'Meta considera que el contenido (o el uso que le estás dando) viola sus reglas: spam, contenido engañoso, categoría incorrecta, etc.',
            'solucion' => 'Deja de enviarla. En WhatsApp Manager mira el motivo de rechazo o pausa. Crea una plantilla nueva, con otra redacción y la categoría correcta, y espera la aprobación.',
        ],
        '132012' => [
            'titulo' => 'El formato de las variables no coincide',
            'motivo' => 'Las variables no van en el formato que la plantilla define (texto, moneda, fecha, imagen, documento, botón).',
            'solucion' => 'Rellena cada hueco como está diseñado: si el encabezado es imagen, manda imagen; si una variable es fecha, usa fecha. No pongas texto donde va un archivo.',
        ],
        '132015' => [
            'titulo' => 'La plantilla está pausada por baja calidad',
            'motivo' => 'La gente la marcó como spam o no la abre. Meta la pausó 3 horas la primera vez, 6 la segunda, y a la tercera la desactiva. También puede ser el «pacing» (Meta la suelta de a poco).',
            'solucion' => 'No la reenvíes ahora. Usa otra plantilla. Mejora el texto, el público y la frecuencia. Cuando vuelva a Activa (o la despauses en WhatsApp Manager si era pacing), recién ahí reanuda.',
        ],
        '132016' => [
            'titulo' => 'La plantilla quedó desactivada para siempre',
            'motivo' => 'Se pausó demasiadas veces por baja calidad y Meta la apagó de forma permanente.',
            'solucion' => 'No se puede reactivar. Crea una plantilla nueva, con otro nombre y otro texto, pide aprobación y úsala en su lugar.',
        ],
        '132018' => [
            'titulo' => 'Las variables de la plantilla no validan',
            'motivo' => 'Hay un problema en los parámetros de algún bloque (encabezado, cuerpo, botones) al momento de enviar.',
            'solucion' => 'Revisa cada variable y el archivo del encabezado. Vuelve a elegir la plantilla en Belly para que se recarguen los campos, completa todo y reenvía.',
        ],
        '132068' => [
            'titulo' => 'El flujo de WhatsApp está bloqueado',
            'motivo' => 'La plantilla usa un Flow que Meta tiene en estado bloqueado.',
            'solucion' => 'En el administrador de Flows de WhatsApp corrige el flujo (errores, política). Cuando deje de estar bloqueado, reintenta.',
        ],
        '132069' => [
            'titulo' => 'El flujo está limitado esta hora',
            'motivo' => 'Ese Flow ya se mandó 10 veces en la última hora (estado throttled).',
            'solucion' => 'Espera una hora o corrige el Flow. Mientras tanto usa otra plantilla sin ese flujo.',
        ],

        // Registro del número
        '133000' => [
            'titulo' => 'Falló una baja anterior del número',
            'motivo' => 'El intento previo de dar de baja el número no terminó bien.',
            'solucion' => 'Vuelve a dar de baja el número y recién después regístralo otra vez.',
        ],
        '133004' => [
            'titulo' => 'Servidor de registro no disponible',
            'motivo' => 'Meta no pudo registrar el número porque el servicio está caído.',
            'solucion' => 'Espera y reintenta el registro. Mira el estado de la plataforma de WhatsApp.',
        ],
        '133005' => [
            'titulo' => 'PIN de dos pasos incorrecto',
            'motivo' => 'El PIN de verificación en dos pasos del número no coincide.',
            'solucion' => 'Usa el PIN correcto. Si lo olvidaste, desactiva la verificación en dos pasos en WhatsApp Manager y crea uno nuevo.',
        ],
        '133006' => [
            'titulo' => 'Hay que verificar el número antes',
            'motivo' => 'El teléfono aún no está verificado, así que no se puede registrar.',
            'solucion' => 'Pide el código de verificación, confírmalo y luego registra el número.',
        ],
        '133008' => [
            'titulo' => 'Demasiados intentos de PIN',
            'motivo' => 'Se adivinó mal el PIN de dos pasos demasiadas veces.',
            'solucion' => 'Espera el tiempo que indica Meta (en el detalle del error) y prueba de nuevo con el PIN correcto.',
        ],
        '133009' => [
            'titulo' => 'El PIN se ingresó demasiado rápido',
            'motivo' => 'Meta detectó intentos de PIN muy seguidos.',
            'solucion' => 'Espera un momento y vuelve a ingresar el PIN una sola vez.',
        ],
        '133010' => [
            'titulo' => 'El número no está en WhatsApp Business',
            'motivo' => 'Ese teléfono no está registrado en la plataforma Cloud API.',
            'solucion' => 'Registra el número en Meta y conéctalo en Belly antes de enviar.',
        ],
        '133015' => [
            'titulo' => 'El número se borró hace poco',
            'motivo' => 'Se eliminó recientemente y Meta todavía está terminando el borrado.',
            'solucion' => 'Espera 5 minutos y vuelve a registrarlo. No lo intentes en bucle.',
        ],
        '134011' => [
            'titulo' => 'Falta aceptar los términos de pagos',
            'motivo' => 'La cuenta aún no aceptó los términos de WhatsApp Payments.',
            'solucion' => 'Abre el enlace que viene en el error de Meta, acepta los términos y reintenta.',
        ],
        '135000' => [
            'titulo' => 'Error en los datos del envío',
            'motivo' => 'Algo en la petición no está bien (o Meta descartó el mensaje por el ritmo de la cartera de negocios).',
            'solucion' => 'Revisa la plantilla (nombre, idioma, variables, archivo). Si estás haciendo un masivo grande, baja el ritmo y reintenta más tarde.',
        ],
        '137000' => [
            'titulo' => 'No coincidió la identidad del usuario',
            'motivo' => 'La verificación de identidad (clave) de ese WhatsApp no coincidió.',
            'solucion' => 'Pídele al cliente por otro medio que te confirme el número y que te escriba él primero. Luego reintenta.',
        ],

        // Marketing Messages API
        '134100' => [
            'titulo' => 'Solo se admiten plantillas de marketing',
            'motivo' => 'Esta vía no acepta plantillas de utilidad ni de autenticación.',
            'solucion' => 'Elige una plantilla de categoría Marketing, o envía esta desde el chat normal de Belly.',
        ],
        '134101' => [
            'titulo' => 'La plantilla todavía se está sincronizando',
            'motivo' => 'Acabas de crearla y Meta tarda hasta 10 minutos en dejarla lista para enviar (sobre todo marketing).',
            'solucion' => 'Espera 10 minutos y vuelve a enviarla. No la edites mientras tanto.',
        ],
        '134102' => [
            'titulo' => 'La plantilla no está disponible',
            'motivo' => 'No se pudo sincronizar el anuncio o la cuenta no está dada de alta en la API de marketing.',
            'solucion' => 'Confirma en Meta que la cuenta esté ONBOARDED a mensajes de marketing. Si ya lo está y sigue, espera o contacta a soporte de Meta.',
        ],
        '1752041' => [
            'titulo' => 'Ese cliente ya fue invitado',
            'motivo' => 'Otro socio ya pidió dar de alta a ese negocio en mensajes de marketing. Solo vale la primera invitación.',
            'solucion' => 'No hay que hacer nada: las cuentas de WhatsApp elegibles se dan de alta solas.',
        ],

        // Crear / editar plantillas
        '2388019' => [
            'titulo' => 'Llegaste al tope de plantillas',
            'motivo' => 'Esta cuenta ya tiene el máximo de plantillas (250 si el portafolio no está verificado; más si sí).',
            'solucion' => 'Borra plantillas que ya no uses en WhatsApp Manager y luego crea la nueva.',
        ],
        '2388024' => [
            'titulo' => 'Ya existe una plantilla con ese nombre',
            'motivo' => 'Ese nombre + idioma ya está ocupado en la cuenta.',
            'solucion' => 'Usa otro nombre, u otro idioma para el mismo nombre. No se pueden duplicar.',
        ],
        '2388039' => [
            'titulo' => 'Esa plantilla no se puede editar ahora',
            'motivo' => 'Está en revisión u otro estado que no admite cambios. Además hay un tope diario de ediciones.',
            'solucion' => 'Espera a que Meta la apruebe o rechace. Si ya se editó mucho hoy, espera a mañana.',
        ],
        '2388040' => [
            'titulo' => 'Un campo se pasó de caracteres',
            'motivo' => 'El encabezado, el cuerpo, el pie o una variable supera el máximo que permite WhatsApp.',
            'solucion' => 'Acorta el texto que indica el error (cuerpo 1024, encabezado 60, pie 60, botón 25, aprox.).',
        ],
        '2388047' => [
            'titulo' => 'El encabezado de la plantilla está mal',
            'motivo' => 'El formato del HEADER no es válido (variables, negritas o el archivo de ejemplo).',
            'solucion' => 'Corrige el encabezado según el aviso de Meta. Las variables no pueden ir al inicio ni al final.',
        ],
        '2388072' => [
            'titulo' => 'El cuerpo de la plantilla está mal',
            'motivo' => 'El BODY tiene formato inválido (demasiadas variables, markdown mal usado, etc.).',
            'solucion' => 'Sigue las reglas de plantillas de Meta: menos variables, texto claro, sin variables pegadas al borde.',
        ],
        '2388073' => [
            'titulo' => 'El pie de la plantilla está mal',
            'motivo' => 'El FOOTER no cumple el formato de Meta.',
            'solucion' => 'Acorta o simplifica el pie. El pie no lleva variables.',
        ],
        '2388293' => [
            'titulo' => 'Demasiadas variables para tan poco texto',
            'motivo' => 'Meta no deja plantillas que son casi solo huecos {{1}} {{2}} con poco texto alrededor.',
            'solucion' => 'Escribe más texto fijo o quita variables. El mensaje tiene que entenderse sin rellenar nada.',
        ],
        '2388299' => [
            'titulo' => 'La variable no puede ir al inicio ni al final',
            'motivo' => 'WhatsApp no permite que el cuerpo o el encabezado empiecen o terminen con {{1}}.',
            'solucion' => 'Pon texto fijo antes y después de cada variable y vuelve a enviarla a revisión.',
        ],

        // Insights / sync (poco frecuentes en el chat)
        '200005' => [
            'titulo' => 'Aún no hay estadísticas de plantillas',
            'motivo' => 'Esta cuenta no puede activar aún el analítica de plantillas.',
            'solucion' => 'No afecta el envío. Espera a que Meta habilite las estadísticas para esa cuenta.',
        ],
        '200006' => [
            'titulo' => 'Las estadísticas no se pueden apagar',
            'motivo' => 'Cuando se enciende el analítica de plantillas, ya no se puede desactivar.',
            'solucion' => 'Déjalo encendido. No es un error de envío.',
        ],
        '200007' => [
            'titulo' => 'Estadísticas de plantillas no activadas',
            'motivo' => 'Todavía no encendiste el analítica de plantillas en esa cuenta.',
            'solucion' => 'Actívalo en WhatsApp Manager si lo necesitas. Los envíos siguen funcionando igual.',
        ],
        '2494100' => [
            'titulo' => 'El número está en mantenimiento',
            'motivo' => 'Meta puso ese teléfono en modo mantenimiento.',
            'solucion' => 'Espera unos minutos y reintenta.',
        ],
    ];
}
