<?php

namespace Belly\Commands;

use Belly\AgenteIa\Domain\Busqueda;
use Belly\AgenteIa\Domain\Compatibilidad;
use Belly\AgenteIa\Domain\ConfigHerramientas;
use Belly\AgenteIa\Domain\ContextoAtencion;
use Belly\AgenteIa\Domain\Identificador;
use Belly\AgenteIa\Domain\ModeloLenguaje;
use Belly\AgenteIa\Domain\OfertaProducto;
use Belly\AgenteIa\Services\AgenteRepositorio;
use Belly\AgenteIa\Services\Herramientas;
use Belly\AgenteIa\Services\RespondedorIa;
use Belly\AgenteIa\UseCases\AgenteIaUseCase;
use Belly\AgenteIa\UseCases\BaseReferenciasUseCase;
use Belly\Catalogo\UseCases\ImportarCatalogoUseCase;
use Belly\Catalogo\UseCases\ProductoUseCase;
use Belly\Configuracion\UseCases\PagoUseCase;
use Belly\Configuracion\UseCases\PlanUseCase;
use Belly\Services\Autorizacion;
use Belly\Services\ContextoEmpresa;
use Belly\Services\EstadoCuenta;
use Belly\Services\ModulosPlan;
use Belly\Services\HojaCalculo;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Comprueba las herramientas del asistente IA sin gastar en OpenAI: reglas (identificadores, compatibilidad, stock,
 * por mayor) y conversaciones completas con un modelo de guion que pide las herramientas como lo haría la IA.
 * Todo corre dentro de una transacción que se deshace al final: no deja datos.
 */
class AutopruebaAgenteIa extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'ia:autoprueba';
    protected $description = 'Prueba las herramientas del asistente IA (sin OpenAI y sin dejar datos).';
    protected $usage = 'ia:autoprueba [--empresa ID]';
    protected $options = ['--empresa' => 'Empresa donde correr la prueba (por defecto la primera).'];

    private int $bien = 0;
    private ?int $empresaPlanes = null;
    /** @var list<string> */
    private array $fallas = [];

    public function run(array $params)
    {
        helper('vip2system');
        $this->reglas();

        $db = db_connect();
        $idEmpresa = (int) (CLI::getOption('empresa') ?? $db->table('empresa')->select('id')->orderBy('id')->get(1)->getRow('id'));
        if ($idEmpresa <= 0) {
            CLI::error('No hay empresas para probar.');

            return EXIT_ERROR;
        }

        $db->transBegin();
        try {
            ContextoEmpresa::ejecutarComo($idEmpresa, fn () => $this->conversaciones($idEmpresa));
            $this->planes();
        } catch (\Throwable $e) {
            $this->fallas[] = 'Excepción: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
        } finally {
            $db->transRollback();
            if ($this->empresaPlanes !== null) {
                EstadoCuenta::olvidar($this->empresaPlanes);
                cache()->delete('suscripciones_bloqueadas');
            }
        }

        CLI::newLine();
        foreach ($this->fallas as $falla) {
            CLI::write('  ✗ ' . $falla, 'red');
        }
        CLI::write("Correctas: {$this->bien} · Fallidas: " . count($this->fallas), $this->fallas === [] ? 'green' : 'red');

        return $this->fallas === [] ? EXIT_SUCCESS : EXIT_ERROR;
    }

    // ───────────── planes ─────────────

    /** Módulos coherentes y plan colaborador, con una empresa que no sea la del dueño. */
    private function planes(): void
    {
        CLI::newLine();
        CLI::write('Planes', 'yellow');

        $soloIa = ModulosPlan::normalizar(['ia' => true]);
        $this->ok($soloIa['ia'] && $soloIa['reparto'], 'un plan con IA siempre trae el reparto');
        $this->ok(ModulosPlan::normalizar(['catalogo', 'ia'])['reparto'], 'también si los módulos vienen como lista');
        $negocio = ModulosPlan::deFila(['clave' => 'base', 'modulos' => null, 'incluye_agente_ia' => 1]);
        $this->ok($negocio['ia'] && $negocio['reparto'] && ! $negocio['envios'], 'plan viejo con «incluye IA»: suma IA y reparto, nada más');
        $this->ok(ModulosPlan::deFila(['clave' => 'base', 'colaborador' => 1]) === ModulosPlan::todos(), 'colaborador trae todos los módulos');

        $db = db_connect();
        $colaborador = $db->table('plan')->where('colaborador', 1)->where('deleted_at', null)->get()->getRowArray();
        $this->ok($colaborador !== null, 'existe el plan colaborador');
        $negocioFila = $db->table('plan')->where('clave', 'base')->where('deleted_at', null)->get()->getRowArray();
        $this->ok($negocioFila !== null && ! ModulosPlan::deFila($negocioFila)['reparto'], 'Negocio sigue sin reparto');
        $publicos = array_column((new PlanUseCase())->catalogoActivo(), 'clave');
        $this->ok(! in_array('colaborador', $publicos, true), 'colaborador no se ofrece en Membresía');
        $registro = array_column((new PlanUseCase())->catalogoRegistro(), 'clave');
        $this->ok(in_array('colaborador', $registro, true), 'colaborador se ofrece al registrarse');

        $empresa = null;
        foreach ($db->table('empresa')->select('id')->where('deleted_at', null)->orderBy('id')->get()->getResultArray() as $fila) {
            if (! Autorizacion::esEmpresaDueño((int) $fila['id'])) {
                $empresa = (int) $fila['id'];
                break;
            }
        }
        if ($colaborador === null || $negocioFila === null || $empresa === null) {
            return;
        }

        $db->table('empresa')->where('id', $empresa)->update(['id_plan' => $negocioFila['id'], 'plan' => 'base']);
        $this->ok(! ModulosPlan::permite($empresa, 'reparto') && ! ModulosPlan::permite($empresa, 'ia'), 'en Negocio no hay IA ni reparto');
        if ($db->tableExists('adicional') && $db->tableExists('empresa_adicional')) {
            $db->table('adicional')->insert(['clave' => 'prueba-ia-autoprueba', 'nombre' => 'IA', 'campo' => 'incluye_agente_ia', 'cantidad' => 1, 'precio_mensual' => 50, 'moneda' => 'PEN', 'maximo' => 1, 'activo' => 1, 'orden' => 0]);
            $db->table('empresa_adicional')->insert(['id_empresa' => $empresa, 'id_adicional' => $db->insertID(), 'cantidad' => 1]);
            $this->ok(ModulosPlan::permite($empresa, 'ia') && ModulosPlan::permite($empresa, 'reparto'), 'con el adicional de IA también se abre el reparto');
        }

        $this->empresaPlanes = $empresa;
        $db->table('empresa')->where('id', $empresa)->update(['id_plan' => $colaborador['id'], 'plan' => 'colaborador']);
        (new PagoUseCase())->asegurarCargoMes($empresa, cupo()->planBase($empresa));
        $plan = cupo()->deEmpresa($empresa);
        $topes = array_filter($plan, static fn ($v, $k): bool => str_starts_with((string) $k, 'max_') && (int) $v !== 0, ARRAY_FILTER_USE_BOTH);
        $this->ok($plan['modulos'] === ModulosPlan::todos() && $topes === [], 'colaborador: todos los módulos y ningún tope');
        $this->ok(! $db->tableExists('suscripcion') || ($db->table('suscripcion')->where('id_empresa', $empresa)->get()->getRowArray()['estado'] ?? 'activa') === 'activa', 'colaborador: la cuenta queda activa');
        $this->ok($db->table('pago')->where('id_empresa', $empresa)->whereIn('estado', ['pendiente', 'vencido'])->countAllResults() === 0, 'colaborador: no queda nada por pagar (ni el adicional)');
    }

    // ───────────── reglas puras ─────────────

    private function reglas(): void
    {
        CLI::write('Reglas', 'yellow');

        $this->ok(Identificador::normalizar(' abc-123 ', 'placa') === 'ABC123', 'placa se normaliza sin guion ni espacios');
        $this->ok(Identificador::valido('ABC123', 'placa'), 'placa ABC123 es válida');
        $this->ok(! Identificador::valido('ABCDEF', 'placa'), 'placa sin números no es válida');
        $this->ok(Identificador::valido('MR0HA3CD100123456', 'vin'), 'VIN de 17 caracteres es válido');
        $this->ok(! Identificador::valido('MR0HA3CD10012345', 'vin'), 'VIN de 16 caracteres no es válido');
        $this->ok(! Identificador::valido('MROHA3CD1OO123456', 'vin'), 'VIN con letra O no es válido');
        $this->ok(! Identificador::valido('IR0HA3CD100123456', 'vin'), 'VIN con letra I no es válido');

        $hilux = [['marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2016-2022']];
        $this->ok(Compatibilidad::evaluar($hilux, ['marca' => 'TOYOTA', 'modelo' => 'hilux', 'anio' => '2018']) === Compatibilidad::EXACTA, 'compatibilidad exacta con rango de años');
        $this->ok(Compatibilidad::evaluar($hilux, ['marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2014']) === null, 'año fuera de rango no le sirve');
        $this->ok(Compatibilidad::evaluar($hilux, ['marca' => 'Toyota', 'modelo' => 'Hilux']) === Compatibilidad::POSIBLE, 'marca y modelo sin año: posible');
        $this->ok(Compatibilidad::evaluar($hilux, ['marca' => 'Toyota']) === Compatibilidad::POSIBLE, 'solo marca: posible');
        $this->ok(Compatibilidad::evaluar($hilux, ['marca' => 'Nissan']) === null, 'otra marca: no le sirve');
        $this->ok(Compatibilidad::evaluar([], ['marca' => 'Toyota']) === Compatibilidad::SIN_DATO, 'producto sin «aplica a»: no registrada');
        $this->ok(Compatibilidad::evaluar($hilux, ['placa' => 'ABC123']) === Compatibilidad::SIN_DATO, 'solo placa no registrada: no se puede evaluar');
        $this->ok(Compatibilidad::evaluar([['vin' => 'MR0HA3CD10']], ['vin' => 'MR0HA3CD10ZZZ9999'], ['vin' => 10]) === Compatibilidad::EXACTA, 'VIN compara los primeros 10 caracteres');
        $this->ok(Compatibilidad::evaluar([['vin' => 'MR0HA3CD10']], ['vin' => 'MR0HA3CD20ZZZ9999'], ['vin' => 10]) === null, 'VIN de otro modelo no le sirve');
        $this->ok(Compatibilidad::valorCoincide('Hilux / Fortuner', 'Fortuner'), 'varias opciones separadas por /');
        $this->ok(Compatibilidad::valorCoincide('2016+', '2023'), '«2016+» incluye años posteriores');
        $this->ok(Compatibilidad::valorCoincide('Hilux', 'Hilux Revo') && ! Compatibilidad::valorCoincide('Hilux Revo', 'Hilux'), 'el modelo del cliente puede ser más específico, no al revés');

        $this->ok(Busqueda::palabras('¿Tienes pastillas de freno delanteras?') === ['pastilla', 'freno', 'delantera'], 'búsqueda: quita palabras vacías y plurales');
        $this->ok(Busqueda::palabras('motores') === ['motor'], 'búsqueda: motores → motor');

        $config = ConfigHerramientas::plantillas()['repuestos']['config'];
        $config = ConfigHerramientas::normalizar($config);
        $producto = ['id' => 1, 'nombre' => 'Pastilla', 'precio' => 180, 'precio_oferta' => null, 'moneda' => 'PEN', 'stock' => 12, 'disponibilidad' => 'disponible', 'vende_mayor' => 1, 'precio_mayor' => 140, 'mayor_desde' => 10];
        $menor = OfertaProducto::presentar($producto, $config, false, null, Compatibilidad::EXACTA);
        $this->ok(! isset($menor['stock']) && $menor['disponible'] === 'sí' && $menor['precio'] === 'S/ 180.00', 'por menor: precio normal y sin cantidad en stock');
        $mayor = OfertaProducto::presentar($producto, $config, true, 20, Compatibilidad::EXACTA);
        $this->ok(($mayor['stock'] ?? null) === 12 && $mayor['precio'] === 'S/ 140.00' && $mayor['tipo_venta'] === 'mayor', 'por mayor: stock real y precio por mayor');
        $this->ok(str_contains($mayor['indicacion'] ?? '', 'no alcanza'), 'por mayor: avisa si la cantidad supera el stock');
        $pocas = OfertaProducto::presentar($producto, $config, true, 4, Compatibilidad::EXACTA);
        $this->ok(str_contains($pocas['indicacion'] ?? '', 'desde 10'), 'por mayor: avisa la cantidad mínima');
        $soloMenor = OfertaProducto::presentar(['vende_mayor' => 0] + $producto, $config, true, 20, Compatibilidad::EXACTA);
        $this->ok($soloMenor['tipo_venta'] === 'solo menor' && ! isset($soloMenor['precio']) && ! isset($soloMenor['stock']), 'por mayor de algo que no está en la lista: ni precio ni stock');
        $agotado = OfertaProducto::presentar(['stock' => 0] + $producto, $config, false, null, Compatibilidad::EXACTA);
        $this->ok($agotado['disponible'] === 'no, agotado' && ! isset($agotado['precio']), 'agotado: no da precio y manda pasar a vendedor');
        $visible = OfertaProducto::presentar($producto, ['stock_visible' => true] + $config, false, null, Compatibilidad::EXACTA);
        $this->ok(($visible['stock'] ?? null) === 12, 'si la empresa lo permite, por menor sí muestra el stock');
        $sinMayor = OfertaProducto::presentar($producto, ['venta_mayor' => false] + $config, true, 20, Compatibilidad::EXACTA);
        $this->ok($sinMayor['tipo_venta'] === 'solo menor', 'empresa sin venta por mayor: nunca da precio por mayor');

        $normal = ConfigHerramientas::normalizar(['activo' => 1, 'campos' => [['etiqueta' => 'Talla'], ['etiqueta' => 'Talla'], ['clave' => '!!', 'etiqueta' => '']]]);
        $this->ok(count($normal['campos']) === 1 && $normal['campos'][0]['clave'] === 'talla' && $normal['campos'][0]['prefijo'] === null, 'config: campos sin repetir y con clave a partir de la etiqueta');

        $contexto = ContextoAtencion::limpiar(['datos' => ['placa' => 'ABC123', '<script>' => 'x'], 'fotos' => ['1' => ['lectura' => ['placa' => 'ABC123']]], 'otra' => 'nada']);
        $this->ok($contexto['datos'] === ['placa' => 'ABC123', 'script' => 'x'] && ! isset($contexto['otra']), 'contexto: solo claves conocidas');
    }

    // ───────────── conversaciones simuladas ─────────────

    private function conversaciones(int $idEmpresa): void
    {
        $repo = new AgenteRepositorio();
        $repo->guardarConexion($idEmpresa, 'sk-prueba-sin-uso-real-000000000000', 'sk-…0000');
        $productos = $this->sembrarCatalogo($idEmpresa);
        $this->sembrarReferencias($idEmpresa);

        $repuestos = ConfigHerramientas::plantillas()['repuestos']['config'];
        $idAgente = $repo->insertarAgente($idEmpresa, [
            'nombre' => 'Autoprueba repuestos', 'activo' => true, 'modelo' => 'gpt-4o-mini', 'instrucciones' => null, 'tono' => 'amable',
            'usar_catalogo' => true, 'max_respuestas' => 15, 'palabras_traspaso' => ['asesor'], 'mensaje_traspaso' => null, 'temperatura' => 0.3,
            'herramientas' => ConfigHerramientas::normalizar($repuestos),
        ]);
        $agente = $repo->agente($idEmpresa, $idAgente);

        CLI::write('Repuestos: placa registrada', 'yellow');
        $modelo = $this->modelo([
            [null, [[Herramientas::IDENTIFICAR, ['placa' => 'abc-123']]]],
            [null, [[Herramientas::BUSCAR, ['consulta' => 'pastillas de freno delanteras']]]],
            [null, [[Herramientas::FOTO, ['id_producto' => $productos['bosch']]]]],
            ['Tengo la pastilla Bosch a S/ 180.00, sí tengo disponible.', []],
        ]);
        $r = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'Hola, mi placa es ABC-123, busco pastillas de freno']]);
        $res = $this->resultados($modelo);
        $this->ok(($res[0]['encontrado'] ?? false) && ($res[0]['datos']['modelo'] ?? '') === 'Hilux', 'identifica la placa y trae marca/modelo de la base');
        $nombres = array_column($res[1]['resultados'] ?? [], 'marca');
        $this->ok($nombres === ['Bosch'], 'solo cotiza la pastilla compatible (la de Nissan queda fuera)');
        $this->ok(($res[1]['resultados'][0]['compatibilidad'] ?? '') === Compatibilidad::EXACTA, 'la compatibilidad es exacta');
        $this->ok(! isset($res[1]['resultados'][0]['stock']), 'por menor no le dice a la IA cuántas hay');
        $this->ok(count($r['fotos']) === 1 && str_contains($r['fotos'][0]['url'], 'bosch'), 'la foto del producto se envía (en prueba se junta)');
        $this->ok($r['traspaso'] === null && str_contains((string) $r['texto'], 'Bosch'), 'responde con la cotización');
        $this->ok(($r['contexto']['cotizados'][0]['precio'] ?? '') === 'S/ 180.00', 'recuerda lo cotizado');
        $sistema = $modelo->vistos[0]['mensajes'][0]['content'];
        $this->ok(! str_contains($sistema, 'Catálogo de productos'), 'con herramientas no se manda el catálogo entero');
        $this->ok(count($modelo->vistos[0]['herramientas']) === 4, 'tiene las 4 herramientas');

        CLI::write('Repuestos: cliente quiere comprar', 'yellow');
        $modelo = $this->modelo([
            [null, [[Herramientas::PASAR, ['motivo' => 'Quiere comprar', 'tipo' => 'compra', 'producto' => 'Pastilla de freno Bosch', 'precio' => 'S/ 180.00', 'tipo_venta' => 'menor', 'cantidad' => 1]]]],
        ]);
        $r2 = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'Lo quiero']], $r['contexto']);
        $this->ok($r2['texto'] === $repuestos['mensaje_compra'], 'si la IA no escribe el aviso, usa la frase de compra configurada');
        $this->ok($r2['traspaso'] === 'Quiere comprar', 'pasa el chat a un vendedor');
        $resumen = ContextoAtencion::resumen($r2['contexto'], $agente['herramientas']['campos']);
        $this->ok(($resumen['pedido']['producto'] ?? '') === 'Pastilla de freno Bosch' && $resumen['pedido']['cantidad'] === '1', 'el vendedor recibe el pedido');
        $this->ok(in_array(['etiqueta' => 'Placa', 'valor' => 'ABC123'], $resumen['datos'], true) && in_array(['etiqueta' => 'Modelo', 'valor' => 'Hilux'], $resumen['datos'], true), 'y los datos del vehículo');
        $this->ok(str_contains($modelo->vistos[0]['mensajes'][0]['content'], 'Ya le cotizaste: Pastilla de freno delantera (S/ 180.00'), 'la IA recuerda lo cotizado en el siguiente mensaje');

        CLI::write('Repuestos: VIN que no está en la base (mismo modelo)', 'yellow');
        $idConversacion = 990000 + random_int(1, 9999);
        $enviadas = [];
        $modelo = $this->modelo([
            [null, [[Herramientas::IDENTIFICAR, ['vin' => 'MR0HA3CD10ZZZ9999']]]],
            [null, [[Herramientas::BUSCAR, ['consulta' => 'filtro de aceite']]]],
            [null, [[Herramientas::PASAR, ['motivo' => 'Sin stock', 'tipo' => 'sin_stock']]]],
        ]);
        $r = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'Mi VIN es MR0HA3CD10ZZZ9999, busco filtro de aceite']], [], $idConversacion, function (string $url, string $texto) use (&$enviadas): bool {
            $enviadas[] = $url;

            return true;
        });
        $res = $this->resultados($modelo);
        $this->ok(($res[0]['encontrado'] ?? false) && str_contains((string) $res[0]['fuente'], 'primeros 10'), 'reconoce el modelo por los primeros 10 caracteres del VIN');
        $this->ok(! isset($res[0]['datos']['placa']), 'no le atribuye la placa de otro vehículo');
        $pendiente = db_connect()->table('ia_pendiente')->where('id_empresa', $idEmpresa)->where('valor', 'MR0HA3CD10ZZZ9999')->get()->getRowArray();
        $this->ok($pendiente !== null && $pendiente['campo'] === 'vin' && (int) $pendiente['id_conversacion'] === $idConversacion, 'el VIN nuevo queda en «Placas nuevas por registrar»');
        $this->ok(($pendiente['busca'] ?? '') === 'filtro de aceite', 'con el repuesto que buscaba');
        $this->ok(($res[1]['resultados'][0]['disponible'] ?? '') === 'no, agotado' && ! isset($res[1]['resultados'][0]['precio']), 'el filtro está agotado: no da precio');
        $this->ok($r['texto'] === $repuestos['mensaje_sin_resultado'], 'dice la frase de «no lo tengo» y pasa a vendedor');

        CLI::write('Repuestos: datos inválidos y sin registro', 'yellow');
        $modelo = $this->modelo([
            [null, [[Herramientas::IDENTIFICAR, ['vin' => 'MROHA3CDIO']]]],
            ['¿Me confirmas el VIN? Debe tener 17 caracteres.', []],
        ]);
        $r = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'mi vin es MROHA3CDIO']]);
        $res = $this->resultados($modelo);
        $this->ok(isset($res[0]['error']) && ($r['contexto']['datos'] ?? []) === [], 'un VIN mal escrito no se acepta ni se guarda');

        $modelo = $this->modelo([
            [null, [[Herramientas::IDENTIFICAR, ['placa' => 'ZZZ999']]]],
            [null, [[Herramientas::IDENTIFICAR, ['marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2019']]]],
            [null, [[Herramientas::BUSCAR, ['consulta' => 'pastillas']]]],
            ['Para tu Hilux tengo la pastilla Bosch.', []],
        ]);
        $r = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'placa ZZZ999, es una Toyota Hilux 2019']]);
        $res = $this->resultados($modelo);
        $this->ok(! $res[0]['encontrado'] && str_contains($res[0]['indicacion'] ?? '', 'Marca, Modelo, Año, Motor'), 'placa desconocida: pide marca, modelo, año y motor');
        $this->ok(str_contains($res[0]['nota'] ?? '', 'Placas nuevas'), 'y la anota para registrarla');
        $this->ok(array_column($res[2]['resultados'] ?? [], 'marca') === ['Bosch'] && $res[2]['resultados'][0]['compatibilidad'] === Compatibilidad::EXACTA, 'con marca/modelo/año encuentra lo compatible');
        $this->ok(! db_connect()->table('ia_pendiente')->where('id_empresa', $idEmpresa)->where('valor', 'ZZZ999')->countAllResults(), 'en el chat de prueba no se guarda en pendientes');

        CLI::write('Repuestos: por mayor', 'yellow');
        $modelo = $this->modelo([
            [null, [[Herramientas::BUSCAR, ['consulta' => 'pastilla de freno', 'por_mayor' => true, 'cantidad' => 10]]]],
            ['Por mayor desde 10 unidades a S/ 140.00, tengo 12.', []],
        ]);
        $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'precio por mayor de 10 pastillas']], ['datos' => ['marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2019']]);
        $res = $this->resultados($modelo);
        $this->ok(($res[0]['resultados'][0]['precio'] ?? '') === 'S/ 140.00' && ($res[0]['resultados'][0]['stock'] ?? null) === 12, 'por mayor: precio por mayor y stock real');

        $modelo = $this->modelo([
            [null, [[Herramientas::BUSCAR, ['consulta' => 'pastilla de freno', 'por_mayor' => true, 'cantidad' => 10]]]],
            [null, [[Herramientas::PASAR, ['motivo' => 'Pide por mayor algo que es solo por menor', 'tipo' => 'mayor']]]],
        ]);
        $r = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'por mayor 10']], ['datos' => ['marca' => 'Nissan', 'modelo' => 'Frontier', 'anio' => '2018']]);
        $res = $this->resultados($modelo);
        $this->ok(($res[0]['resultados'][0]['tipo_venta'] ?? '') === 'solo menor' && ! isset($res[0]['resultados'][0]['stock']), 'producto fuera de la lista por mayor: ni precio ni stock');
        $this->ok($r['texto'] === $repuestos['mensaje_solo_menor'], 'responde «solo lo vendo por menor» y pasa a vendedor');

        CLI::write('Repuestos: no existe en el catálogo', 'yellow');
        $modelo = $this->modelo([
            [null, [[Herramientas::BUSCAR, ['consulta' => 'radiador']]]],
            [null, [[Herramientas::PASAR, ['motivo' => 'No registrado', 'tipo' => 'sin_registro']]]],
        ]);
        $r = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => 'tienes radiador?']]);
        $res = $this->resultados($modelo);
        $this->ok(($res[0]['resultados'] ?? null) === [] && str_contains($res[0]['indicacion'], $repuestos['mensaje_sin_resultado']), 'sin resultados indica la frase y pasar a una persona');
        $this->ok($r['texto'] === $repuestos['mensaje_sin_resultado'] && $r['traspaso'] !== null, 'el cliente recibe la frase y pasa a vendedor');

        CLI::write('Repuestos: foto de la tarjeta de propiedad', 'yellow');
        $foto = 'data:image/png;base64,' . base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $modelo = $this->modelo([
            [null, [[Herramientas::IDENTIFICAR, ['placa' => 'ABC123']]]],
            ['Listo, es tu Hilux 2018. ¿Qué repuesto buscas?', []],
        ]);
        $modelo->lectura = ['placa' => 'ABC-123', 'vin' => 'MR0HA3CD1OO123456', 'marca' => null];
        $r = $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => '', 'foto' => ['id' => 'f1', 'data_url' => $foto]]]);
        $usuario = $modelo->vistos[0]['mensajes'][1]['content'] ?? '';
        $this->ok(str_contains($usuario, 'Lectura automática: Placa: ABC123') && ! str_contains($usuario, 'VIN'), 'lee la placa de la foto y descarta un VIN mal leído');
        $this->ok(($r['contexto']['fotos']['f1']['lectura'] ?? []) === ['placa' => 'ABC123'], 'guarda la lectura para no volver a leer la foto');
        $modelo = $this->modelo([['¿Qué repuesto buscas?', []]]);
        $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => '', 'foto' => ['id' => 'f1']], ['rol' => 'asistente', 'texto' => 'Listo'], ['rol' => 'cliente', 'texto' => 'gracias']], $r['contexto']);
        $this->ok($modelo->lecturasPedidas === 0 && str_contains($modelo->vistos[0]['mensajes'][1]['content'], 'Placa: ABC123'), 'la segunda vez usa la lectura guardada');
        $modelo = $this->modelo([['No logro leerla, ¿me escribes la placa?', []]]);
        $modelo->lectura = ['placa' => null, 'vin' => null];
        $this->responder($modelo, $idEmpresa, $agente, [['rol' => 'cliente', 'texto' => '', 'foto' => ['id' => 'f2', 'data_url' => $foto]]]);
        $this->ok(str_contains($modelo->vistos[0]['mensajes'][1]['content'], 'no se pudo leer'), 'foto ilegible: la IA sabe que debe pedir que lo escriba');

        CLI::write('Otros negocios', 'yellow');
        $tienda = ConfigHerramientas::plantillas()['tienda']['config'];
        $idTienda = $repo->insertarAgente($idEmpresa, [
            'nombre' => 'Autoprueba tienda', 'activo' => true, 'modelo' => 'gpt-4o-mini', 'instrucciones' => null, 'tono' => 'amable',
            'usar_catalogo' => true, 'max_respuestas' => 15, 'palabras_traspaso' => [], 'mensaje_traspaso' => null, 'temperatura' => 0.3,
            'herramientas' => ConfigHerramientas::normalizar($tienda),
        ]);
        $modelo = $this->modelo([
            [null, [[Herramientas::BUSCAR, ['consulta' => 'polos rojos']]]],
            ['Tengo el polo rojo a S/ 49.90.', []],
        ]);
        $this->responder($modelo, $idEmpresa, $repo->agente($idEmpresa, $idTienda), [['rol' => 'cliente', 'texto' => 'tienes polos rojos?']]);
        $res = $this->resultados($modelo);
        $nombres = array_column($modelo->vistos[0]['herramientas'], 'function');
        $this->ok(! in_array(Herramientas::IDENTIFICAR, array_column($nombres, 'name'), true), 'una tienda sin campos no tiene «identificar_cliente»');
        $this->ok(($res[0]['resultados'][0]['nombre'] ?? '') === 'Polo rojo' && $res[0]['resultados'][0]['precio'] === 'S/ 49.90' && ! isset($res[0]['resultados'][0]['stock']), 'busca en el catálogo de una tienda cualquiera');

        $idSimple = $repo->insertarAgente($idEmpresa, [
            'nombre' => 'Autoprueba simple', 'activo' => true, 'modelo' => 'gpt-4o-mini', 'instrucciones' => null, 'tono' => 'amable',
            'usar_catalogo' => true, 'max_respuestas' => 15, 'palabras_traspaso' => [], 'mensaje_traspaso' => null, 'temperatura' => 0.3,
            'herramientas' => ConfigHerramientas::porDefecto(),
        ]);
        $modelo = $this->modelo([
            [null, [[Herramientas::BUSCAR, ['consulta' => 'polo']]]],
            ['Hola', []],
        ]);
        $this->responder($modelo, $idEmpresa, $repo->agente($idEmpresa, $idSimple), [['rol' => 'cliente', 'texto' => 'hola']]);
        $this->ok(count($modelo->vistos[0]['herramientas']) === 1 && str_contains($modelo->vistos[0]['mensajes'][0]['content'], 'Polo rojo'), 'un asistente sin herramientas sigue como antes (catálogo en el texto)');
        $this->ok(isset($this->resultados($modelo)[0]['error']), 'y no puede usar herramientas que no tiene');

        CLI::write('Pantallas (casos de uso)', 'yellow');
        $base = new BaseReferenciasUseCase();
        $csv = "Placa;VIN;Marca;Modelo;Año;Motor\nBCD-234;JTFSS22P900123456;Toyota;Hiace;2019;1KD\nX1;;Kia;Rio;2020;\n;9BWZZZ377VT004251;Volkswagen;Gol;2017;1.6\n";
        $importado = $base->importar($csv);
        $this->ok($importado['nuevos'] === 3 && $importado['errores'] === 1, 'importa un CSV con «;» (2 placas/VIN válidos de la fila 1, 1 VIN de la fila 3 y 1 placa inválida)');
        $porPlaca = (new \Belly\AgenteIa\Services\RepositorioHerramientas())->referencia($idEmpresa, 'placa', 'BCD234');
        $this->ok(($porPlaca['anio'] ?? '') === '2019' && ($porPlaca['vin'] ?? '') === 'JTFSS22P900123456', 'la columna «Año» se guarda como anio y la placa sabe su VIN');
        $lista = $base->referencias('Hiace', 1);
        $this->ok($lista['total'] === 2, 'busca en la base por cualquier dato');
        try {
            $base->guardarReferencia(['campo' => 'vin', 'valor' => 'CORTO']);
            $this->ok(false, 'rechaza un VIN inválido al guardarlo a mano');
        } catch (\DomainException) {
            $this->ok(true, 'rechaza un VIN inválido al guardarlo a mano');
        }

        $pendientes = $base->pendientes('pendiente');
        $vin = array_values(array_filter($pendientes, static fn (array $p): bool => $p['valor'] === 'MR0HA3CD10ZZZ9999'))[0] ?? null;
        $this->ok($vin !== null, 'el pendiente aparece en la lista');
        if ($vin !== null) {
            $base->registrarPendiente($vin['id'], ['datos' => ['placa' => 'NEW-777', 'motor' => '2GD']]);
            $repoH = new \Belly\AgenteIa\Services\RepositorioHerramientas();
            $this->ok(($repoH->referencia($idEmpresa, 'vin', 'MR0HA3CD10ZZZ9999')['placa'] ?? '') === 'NEW-777' && $repoH->referencia($idEmpresa, 'placa', 'NEW777') !== null, 'registrar un pendiente lo pasa a la base (VIN y placa)');
            $this->ok(! in_array($vin['id'], array_column($base->pendientes('pendiente'), 'id'), true), 'y sale de pendientes');
        }

        $uso = new AgenteIaUseCase(null, $modelo = $this->modelo([
            [null, [[Herramientas::IDENTIFICAR, ['placa' => 'ABC123']]]],
            ['Es tu Hilux.', []],
        ]));
        $modelo->lectura = ['placa' => 'ABC123'];
        $prueba = $uso->probar($idAgente, [['rol' => 'cliente', 'texto' => '', 'foto_id' => 'a1', 'imagen' => $foto]]);
        $this->ok(($prueba['lecturas']['a1'] ?? '') !== '' && $prueba['respuesta'] === 'Es tu Hilux.' && ($prueba['contexto']['datos']['modelo'] ?? '') === 'Hilux', 'el chat de prueba acepta fotos y devuelve lo que entendió');
        $this->ok(count($prueba['registro']) === 1, 'y lo que hizo el asistente');

        $catalogo = new ProductoUseCase();
        $editado = $catalogo->actualizar($productos['bosch'], ['stock' => '7', 'vende_mayor' => true, 'precio_mayor' => '130,50', 'mayor_desde' => '6', 'equivalentes' => "04465-0K240;\nD2234, 04465-0K240", 'aplica_a' => [['Marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2016-2022'], ['x' => '']]]);
        $this->ok($editado['stock'] === 7 && $editado['precio_mayor'] === 130.5 && $editado['mayor_desde'] === 6 && $editado['equivalentes'] === '04465-0K240, D2234', 'el catálogo guarda stock, precio por mayor y equivalentes sin repetir');
        $this->ok($editado['aplica_a'] === [['marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2016-2022']], 'y «aplica a» limpio');

        $this->importacionCatalogo($catalogo);
    }

    private function importacionCatalogo(ProductoUseCase $catalogo): void
    {
        CLI::write('Importar productos (Excel / CSV)', 'yellow');
        $importar = new ImportarCatalogoUseCase();
        $csv = "Nombre;Familia;Código;Marca;Precio;Stock;Por mayor;Precio mayor;Desde;Equivalentes;Aplica marca;Aplica modelo;Aplica año;Aplica motor\n"
            . "Soporte motor Autoprueba;Motor Autoprueba;AUTO-SOP-1;Nakata;S/ 1,350.00;12;sí;280;6;54402-0K050;Toyota;Hilux;2016-2022;2.4\n"
            . ";;AUTO-SOP-1;;;;;;;;Toyota;Fortuner;2016-2020;2.7\n"
            . "Filtro Autoprueba;motor autoprueba;AUTO-FIL-2;Mann;45,50;0;no;;;;Toyota;Hilux;2016+;\n"
            . ";;;;;;;;;;Toyota;Fortuner;2016+;\n"
            . "Precio malo;;AUTO-X-3;;abc;;;;;;;;;\n";
        $r = $importar->importar($csv);
        $this->ok($r['creados'] === 2 && $r['familias_creadas'] === 1 && count($r['errores']) === 1 && str_starts_with($r['errores'][0], 'Fila 6'), 'crea 2 productos, 1 familia (sin repetirla por mayúsculas) y avisa la fila con precio malo');

        $porCodigo = [];
        foreach ($catalogo->listar(['q' => 'AUTO-']) as $p) {
            $porCodigo[$p['codigo']] = $p;
        }
        $sop = $porCodigo['AUTO-SOP-1'] ?? [];
        $fil = $porCodigo['AUTO-FIL-2'] ?? [];
        $this->ok(($sop['precio'] ?? null) == 1350 && ($sop['stock'] ?? null) === 12 && ($sop['vende_mayor'] ?? false) === true && ($sop['precio_mayor'] ?? null) == 280 && ($sop['mayor_desde'] ?? null) === 6, 'precio con «S/ 1,350.00», stock y venta por mayor');
        $this->ok(count($sop['aplica_a'] ?? []) === 2 && ($sop['aplica_a'][1]['modelo'] ?? '') === 'Fortuner' && ($sop['aplica_a'][0]['anio'] ?? '') === '2016-2022', 'repetir el código suma otra combinación de «Aplica a» (Año → anio)');
        $this->ok(($fil['precio'] ?? null) == 45.5 && ($fil['disponibilidad'] ?? '') === 'agotado' && count($fil['aplica_a'] ?? []) === 2 && ($fil['familia'] ?? '') === 'Motor Autoprueba', 'decimales con coma, stock 0 = agotado y fila sin nombre = otra combinación');

        $r2 = $importar->importar("Código;Stock\nAUTO-SOP-1;30\nAUTO-NUEVO;4\n");
        $sop2 = $catalogo->obtener((int) ($sop['id'] ?? 0));
        $this->ok($r2['actualizados'] === 1 && $r2['creados'] === 0 && $sop2['stock'] === 30 && $sop2['nombre'] === 'Soporte motor Autoprueba' && count($sop2['aplica_a']) === 2, 'actualizar solo el stock por código no borra lo demás');
        $this->ok(count($r2['errores']) === 1 && str_contains($r2['errores'][0], 'ponle nombre'), 'un código nuevo sin nombre se avisa');

        $r3 = $importar->importar("Código;Precio\nAUTO-SOP-1;999\n", false);
        $this->ok($r3['omitidos'] === 1 && $catalogo->obtener((int) $sop['id'])['precio'] == 1350, 'con «no actualizar» deja los existentes como estaban');

        $ruta = $this->xlsxDePrueba();
        try {
            $filas = HojaCalculo::desdeArchivo($ruta, 'productos.xlsx');
            $this->ok(($filas[0][0] ?? '') === 'Nombre' && ($filas[1][2] ?? '') === '99.9' && ($filas[3][0] ?? '') === 'Pastilla Autoprueba XLSX' && HojaCalculo::vacia($filas[2]), 'lee un .xlsx (textos compartidos, números y filas salteadas)');
            $r4 = $importar->importar($filas);
            $this->ok($r4['creados'] === 2 && $r4['errores'] === [], 'e importa productos desde Excel');
        } finally {
            @unlink($ruta);
        }
        try {
            HojaCalculo::desdeArchivo(__FILE__, 'viejo.xls');
            $this->ok(false, 'pide guardar como .xlsx si llega un .xls antiguo');
        } catch (\DomainException) {
            $this->ok(true, 'pide guardar como .xlsx si llega un .xls antiguo');
        }
        try {
            $importar->importar("Precio;Stock\n1;2\n");
            $this->ok(false, 'sin columna Nombre explica qué falta');
        } catch (\DomainException $e) {
            $this->ok(str_contains($e->getMessage(), 'Nombre'), 'sin columna Nombre explica qué falta');
        }
    }

    /** Un .xlsx mínimo como el que guarda Excel: textos compartidos, un número decimal y la fila 3 vacía. */
    private function xlsxDePrueba(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        $zip->open($ruta, \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Productos" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/hoja.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Nombre</t></si><si><t>Código</t></si><si><t>Precio</t></si><si><r><t>Disco </t></r><r><t>Autoprueba XLSX</t></r></si><si><t>AUTO-XL-1</t></si><si><t>Pastilla Autoprueba XLSX</t></si></sst>');
        $zip->addFromString('xl/worksheets/hoja.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row>'
            . '<row r="2"><c r="A2" t="s"><v>3</v></c><c r="B2" t="s"><v>4</v></c><c r="C2"><v>99.900000000000006</v></c></row>'
            . '<row r="4"><c r="A4" t="s"><v>5</v></c><c r="C4" t="inlineStr"><is><t>45</t></is></c></row>'
            . '</sheetData></worksheet>');
        $zip->close();

        return $ruta;
    }

    /** @return array<string, int> */
    private function sembrarCatalogo(int $idEmpresa): array
    {
        $producto = static function (array $d) use ($idEmpresa): int {
            db_connect()->table('producto')->insert($d + [
                'id_empresa' => $idEmpresa, 'tipo' => 'producto', 'moneda' => 'PEN', 'activo' => 1, 'disponibilidad' => 'disponible',
                'detalles' => '[]', 'imagenes' => '[]', 'variantes' => '[]', 'visible_catalogo' => 1, 'orden' => 0, 'destacado' => 0,
            ]);

            return (int) db_connect()->insertID();
        };

        return [
            'bosch' => $producto([
                'nombre' => 'Pastilla de freno delantera', 'marca' => 'Bosch', 'codigo' => 'BP-1001', 'equivalentes' => '04465-0K240, D2234',
                'precio' => 180, 'stock' => 12, 'vende_mayor' => 1, 'precio_mayor' => 140, 'mayor_desde' => 10,
                'aplica_a' => json_encode([['marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2016-2022']]),
                'imagen_url' => 'https://ejemplo.test/bosch.jpg',
            ]),
            'nisshinbo' => $producto([
                'nombre' => 'Pastilla de freno delantera', 'marca' => 'Nisshinbo', 'codigo' => 'BP-2002', 'precio' => 150, 'stock' => 5, 'vende_mayor' => 0,
                'aplica_a' => json_encode([['marca' => 'Nissan', 'modelo' => 'Frontier', 'anio' => '2015-2020']]),
            ]),
            'filtro' => $producto([
                'nombre' => 'Filtro de aceite', 'marca' => 'Toyota', 'codigo' => 'FA-90915', 'precio' => 35, 'stock' => 0,
                'aplica_a' => json_encode([['vin' => 'MR0HA3CD10']]),
            ]),
            'polo' => $producto(['nombre' => 'Polo rojo', 'marca' => 'Básicos', 'precio' => 49.9, 'stock' => 3, 'aplica_a' => null]),
        ];
    }

    private function sembrarReferencias(int $idEmpresa): void
    {
        $repo = new \Belly\AgenteIa\Services\RepositorioHerramientas();
        $vehiculo = ['marca' => 'Toyota', 'modelo' => 'Hilux', 'anio' => '2018', 'motor' => '2GD-FTV'];
        $repo->guardarReferencia($idEmpresa, 'placa', 'ABC123', $vehiculo + ['vin' => 'MR0HA3CD100123456']);
        $repo->guardarReferencia($idEmpresa, 'vin', 'MR0HA3CD100123456', $vehiculo + ['placa' => 'ABC123']);
    }

    /**
     * @param array<string, mixed> $agente
     * @param list<array<string, mixed>> $charla
     * @param array<string, mixed> $contexto
     * @return array<string, mixed>
     */
    private function responder(ModeloLenguaje $modelo, int $idEmpresa, array $agente, array $charla, array $contexto = [], ?int $idConversacion = null, ?callable $enviarFoto = null): array
    {
        return (new RespondedorIa(new AgenteRepositorio(), $modelo))->responder($idEmpresa, $agente, $charla, null, $contexto, $idConversacion, $enviarFoto);
    }

    /** Resultados de las herramientas que vio el modelo en su último paso, en orden. @return list<array<string, mixed>> */
    private function resultados(object $modelo): array
    {
        $ultimo = end($modelo->vistos);
        $resultados = [];
        foreach ($ultimo['mensajes'] ?? [] as $mensaje) {
            if (($mensaje['role'] ?? '') === 'tool') {
                $resultados[] = json_decode((string) $mensaje['content'], true);
            }
        }

        return $resultados;
    }

    /** Modelo de guion: cada paso es [texto, [[herramienta, argumentos], …]]. */
    private function modelo(array $pasos): ModeloLenguaje
    {
        return new class ($pasos) implements ModeloLenguaje {
            /** @var list<array{mensajes: array, herramientas: array}> */
            public array $vistos = [];
            /** @var array<string, ?string> */
            public array $lectura = [];
            public int $lecturasPedidas = 0;

            public function __construct(private array $pasos)
            {
            }

            public function conversar(string $apiKey, string $modelo, array $mensajes, float $temperatura, array $herramientas): array
            {
                $this->vistos[] = ['mensajes' => $mensajes, 'herramientas' => $herramientas];
                [$texto, $pedidas] = array_shift($this->pasos) ?? ['(sin guion)', []];
                $llamadas = [];
                foreach ($pedidas as $i => [$nombre, $argumentos]) {
                    $llamadas[] = ['id' => 'call_' . count($this->vistos) . '_' . $i, 'nombre' => $nombre, 'argumentos' => $argumentos];
                }
                $mensaje = ['role' => 'assistant', 'content' => $texto];
                if ($llamadas !== []) {
                    $mensaje['tool_calls'] = array_map(static fn (array $l): array => [
                        'id' => $l['id'], 'type' => 'function', 'function' => ['name' => $l['nombre'], 'arguments' => json_encode($l['argumentos'])],
                    ], $llamadas);
                }

                return ['texto' => $texto, 'llamadas' => $llamadas, 'mensaje' => $mensaje];
            }

            public function leerImagen(string $apiKey, string $modelo, string $imagenDataUrl, array $campos): array
            {
                $this->lecturasPedidas++;

                return array_intersect_key($this->lectura, $campos) + array_fill_keys(array_keys($campos), null);
            }

            public function verificar(string $apiKey): void
            {
            }
        };
    }

    private function ok(bool $condicion, string $que): void
    {
        if ($condicion) {
            $this->bien++;
            CLI::write('  ✓ ' . $que, 'green');

            return;
        }
        $this->fallas[] = $que;
        CLI::write('  ✗ ' . $que, 'red');
    }
}
