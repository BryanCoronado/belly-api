<?php

namespace Belly\Commands;

use Belly\Flujos\Domain\MotorFlujo;
use Belly\Flujos\Domain\PlantillasFlujo;
use Belly\Flujos\Domain\TiposNodo;
use Belly\Flujos\Domain\TurnosEquipo;
use Belly\Flujos\Domain\ValidadorFlujo;
use Belly\Reparto\Domain\DirectorioReparto;
use Belly\Reparto\Domain\Estrategia;
use Belly\Reparto\Domain\MotorReparto;
use Belly\Reparto\Domain\NodosReparto;
use Belly\Reparto\Domain\ValidadorReparto;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DateTimeImmutable;

/**
 * Genera miles de lienzos de reparto y de flujos al azar y comprueba que el chat siempre tenga
 * un solo dueño: una persona, un asistente o un flujo, nunca dos a la vez. No usa la base ni OpenAI.
 */
class AutopruebaCombinaciones extends BaseCommand
{
    protected $group = 'Belly';
    protected $name = 'belly:combinaciones';
    protected $description = 'Prueba miles de combinaciones de reparto, flujos y paso a la IA (sin base de datos).';
    protected $usage = 'belly:combinaciones [--n 2000] [--semilla 1]';
    protected $options = ['--n' => 'Cuántos lienzos y flujos generar de cada tipo.', '--semilla' => 'Repite la misma tanda.'];

    private const TIPOS_REPARTO = [
        NodosReparto::ASESOR_PREVIO, NodosReparto::HORARIO, NodosReparto::CLIENTE, NodosReparto::ORIGEN, NodosReparto::NUMERO,
        NodosReparto::PALABRAS, NodosReparto::DIVIDIR, NodosReparto::TURNOS_GRUPOS, NodosReparto::REPARTIR,
        NodosReparto::PERSONA, NodosReparto::AGENTE_IA, NodosReparto::FLUJO_BOT,
    ];
    private const TIPOS_FLUJO = [
        TiposNodo::MENSAJE, TiposNodo::BOTONES, TiposNodo::PREGUNTA, TiposNodo::CONDICION, TiposNodo::DIVIDIR,
        TiposNodo::VARIABLE, TiposNodo::TEMPERATURA, TiposNodo::ASESOR, TiposNodo::IA, TiposNodo::FIN, TiposNodo::ESPERA,
    ];
    private const ENTRADAS = ['hola', '1', 'Uno', 'Dos', 'asesor', 'ana@correo.com', '42', 'precio', ''];

    private int $casos = 0;
    /** @var array<string, int> */
    private array $conteo = [];
    /** @var list<string> */
    private array $fallas = [];

    public function run(array $params)
    {
        $n = max(10, (int) (CLI::getOption('n') ?? 2000));
        mt_srand((int) (CLI::getOption('semilla') ?? random_int(1, PHP_INT_MAX)));

        $this->escenarioHorarioDosAgentes();
        $this->escenarioPorNumero();
        for ($i = 0; $i < $n; $i++) {
            $this->repartoAlAzar($i);
        }
        $this->escenarioFlujoAIa();
        $this->plantillas();
        for ($i = 0; $i < $n; $i++) {
            $this->flujoAlAzar($i);
        }

        CLI::newLine();
        foreach ($this->conteo as $clave => $veces) {
            CLI::write(sprintf('  %-34s %d', $clave, $veces));
        }
        foreach (array_slice($this->fallas, 0, 25) as $falla) {
            CLI::write('  ✗ ' . $falla, 'red');
        }
        CLI::write("Combinaciones probadas: {$this->casos} · Fallidas: " . count($this->fallas), $this->fallas === [] ? 'green' : 'red');

        return $this->fallas === [] ? EXIT_SUCCESS : EXIT_ERROR;
    }

    // ───────────── reparto ─────────────

    /** Mañana atiende el asistente 1, tarde el 2, fuera de horario un flujo. Se revisa cada cuarto de hora de la semana. */
    private function escenarioHorarioDosAgentes(): void
    {
        $lienzo = [
            'nodos' => [
                ['id' => 'inicio', 'tipo' => NodosReparto::INICIO, 'datos' => ['id_usuario_respaldo' => 1]],
                ['id' => 'h', 'tipo' => NodosReparto::HORARIO, 'datos' => ['tramos' => [
                    ['id' => 'manana', 'dias' => [1, 2, 3, 4, 5, 6], 'desde' => '08:00', 'hasta' => '14:00'],
                    ['id' => 'tarde', 'dias' => [1, 2, 3, 4, 5, 6], 'desde' => '14:00', 'hasta' => '22:00'],
                ]]],
                ['id' => 'ia1', 'tipo' => NodosReparto::AGENTE_IA, 'datos' => ['id_agente' => 1]],
                ['id' => 'ia2', 'tipo' => NodosReparto::AGENTE_IA, 'datos' => ['id_agente' => 2]],
                ['id' => 'bot', 'tipo' => NodosReparto::FLUJO_BOT, 'datos' => ['id_usuario' => 3, 'id_flujo' => 7]],
                ['id' => 'todos', 'tipo' => NodosReparto::REPARTIR, 'datos' => ['id_grupo' => null, 'estrategia' => Estrategia::EQUITATIVO]],
                ['id' => 'ana', 'tipo' => NodosReparto::PERSONA, 'datos' => ['id_usuario' => 2]],
            ],
            'conexiones' => [
                ['desde' => 'inicio', 'salida' => 'siguiente', 'hacia' => 'h'],
                ['desde' => 'h', 'salida' => 'manana', 'hacia' => 'ia1'],
                ['desde' => 'h', 'salida' => 'tarde', 'hacia' => 'ia2'],
                ['desde' => 'h', 'salida' => 'fuera', 'hacia' => 'bot'],
                ['desde' => 'ia1', 'salida' => 'humano', 'hacia' => 'todos'],
                ['desde' => 'ia2', 'salida' => 'humano', 'hacia' => 'ana'],
            ],
        ];

        foreach ([true, false] as $agente1Encendido) {
            $directorio = $this->directorio([1 => $agente1Encendido, 2 => true]);
            $lunes = new DateTimeImmutable('2026-12-14 00:00:00');
            for ($minuto = 0; $minuto < 7 * 1440; $minuto += 15) {
                $ahora = $lunes->modify("+{$minuto} minutes");
                $dia = (int) $ahora->format('N');
                $hora = (int) $ahora->format('G');
                $r = MotorReparto::decidir($lienzo, $this->situacion($ahora), $directorio);

                $esperado = match (true) {
                    $dia <= 6 && $hora >= 8 && $hora < 14 => $agente1Encendido ? 'agente:1' : 'asesor',
                    $dia <= 6 && $hora >= 14 && $hora < 22 => 'agente:2',
                    default => 'flujo:7',
                };
                $obtenido = $r['tipo'] === 'agente' ? 'agente:' . $r['id_agente'] : ($r['tipo'] === 'flujo' ? 'flujo:' . ($r['id_flujo'] ?? '') : $r['tipo']);
                $this->revisar($obtenido === $esperado, 'Horario ' . $ahora->format('D H:i') . " esperaba {$esperado} y salió {$obtenido}", 'reparto: horario con 2 asistentes');
            }
        }

        $deTarde = MotorReparto::decidir($lienzo, $this->situacion(new DateTimeImmutable('2026-12-14 15:00')), $this->directorio([1 => true, 2 => true]), 'ia2', 'humano');
        $this->revisar($deTarde['tipo'] === 'asesor' && $deTarde['id_usuario'] === 2, 'El asistente de la tarde no devolvió el chat a Ana', 'reparto: IA pasa a persona');
    }

    /** El número 10 lo atiende el asistente 1, el 11 un flujo y cualquier otro número va a Ana. */
    private function escenarioPorNumero(): void
    {
        $lienzo = [
            'nodos' => [
                ['id' => 'inicio', 'tipo' => NodosReparto::INICIO, 'datos' => ['id_usuario_respaldo' => 1]],
                ['id' => 'num', 'tipo' => NodosReparto::NUMERO, 'datos' => ['numeros' => [10, 11]]],
                ['id' => 'ia1', 'tipo' => NodosReparto::AGENTE_IA, 'datos' => ['id_agente' => 1]],
                ['id' => 'bot', 'tipo' => NodosReparto::FLUJO_BOT, 'datos' => ['id_usuario' => 3, 'id_flujo' => 7]],
                ['id' => 'ana', 'tipo' => NodosReparto::PERSONA, 'datos' => ['id_usuario' => 2]],
            ],
            'conexiones' => [
                ['desde' => 'inicio', 'salida' => 'siguiente', 'hacia' => 'num'],
                ['desde' => 'num', 'salida' => 'n_10', 'hacia' => 'ia1'],
                ['desde' => 'num', 'salida' => 'n_11', 'hacia' => 'bot'],
                ['desde' => 'num', 'salida' => 'otro', 'hacia' => 'ana'],
                ['desde' => 'ia1', 'salida' => 'humano', 'hacia' => 'ana'],
            ],
        ];
        $directorio = $this->directorio([1 => true]);
        foreach ([10 => 'agente:1', 11 => 'flujo:7', 12 => 'asesor:2', 0 => 'asesor:2'] as $idApp => $esperado) {
            $situacion = $this->situacion(new DateTimeImmutable('2026-12-14 10:00')) + ['id_app' => $idApp];
            $r = MotorReparto::decidir($lienzo, $situacion, $directorio);
            $obtenido = match ($r['tipo']) {
                'agente' => 'agente:' . $r['id_agente'],
                'flujo' => 'flujo:' . ($r['id_flujo'] ?? ''),
                default => $r['tipo'] . ':' . ($r['id_usuario'] ?? ''),
            };
            $this->revisar($obtenido === $esperado, "Número {$idApp} esperaba {$esperado} y salió {$obtenido}", 'reparto: un camino por número');
        }
        $limpio = ValidadorReparto::normalizar($lienzo);
        $this->revisar(count($limpio['conexiones']) === 5, 'El validador quitó flechas válidas del paso por número', 'reparto: validador por número');
    }

    private function repartoAlAzar(int $i): void
    {
        $lienzo = $this->lienzoAlAzar();
        $agentes = [1 => (bool) mt_rand(0, 1), 2 => (bool) mt_rand(0, 1), 3 => (bool) mt_rand(0, 1), 4 => false];
        $directorio = $this->directorio($agentes);
        $porId = array_column($lienzo['nodos'], null, 'id');
        $flechas = [];
        foreach ($lienzo['conexiones'] as $c) {
            $flechas[$c['desde'] . ':' . $c['salida']] = true;
        }

        foreach ([0, 1, 2] as $variante) {
            $situacion = $this->situacion(new DateTimeImmutable('2026-12-14 00:00:00 +' . mt_rand(0, 7 * 24 * 60) . ' minutes'));
            $situacion['azar'] = mt_rand(1, 100);
            $situacion['recurrente'] = (bool) mt_rand(0, 1);
            $situacion['asesor_previo'] = mt_rand(0, 1) ? mt_rand(1, 6) : null;
            $situacion['anuncio'] = (bool) mt_rand(0, 1);
            $situacion['texto'] = self::ENTRADAS[array_rand(self::ENTRADAS)];
            $situacion['id_app'] = mt_rand(10, 13);

            $desde = null;
            if ($variante === 2) {
                $agentesDelLienzo = array_values(array_filter($lienzo['nodos'], static fn (array $n): bool => $n['tipo'] === NodosReparto::AGENTE_IA));
                if ($agentesDelLienzo === []) {
                    continue;
                }
                $desde = $agentesDelLienzo[array_rand($agentesDelLienzo)]['id'];
            }

            $r = MotorReparto::decidir($lienzo, $situacion, $directorio, $desde, $desde !== null ? 'humano' : null);
            $otra = MotorReparto::decidir($lienzo, $situacion, $directorio, $desde, $desde !== null ? 'humano' : null);
            $caso = "lienzo #{$i}" . ($desde !== null ? " desde {$desde}" : '');

            $this->revisar(in_array($r['tipo'], ['asesor', 'agente', 'flujo', 'ninguno'], true), "{$caso}: tipo desconocido {$r['tipo']}", 'reparto: un solo dueño');
            $this->revisar($r['tipo'] === $otra['tipo'] && $r['id_usuario'] === $otra['id_usuario'] && $r['id_agente'] === $otra['id_agente'], "{$caso}: la misma situación dio dos resultados", 'reparto: misma entrada, mismo dueño');
            $this->revisar(count($r['ruta']) <= 102, "{$caso}: el recorrido no terminó", 'reparto: termina aunque haya ciclos');
            foreach ($r['pasos'] as $paso) {
                $this->revisar(isset($flechas[$paso]), "{$caso}: tomó una flecha que no existe ({$paso})", 'reparto: solo flechas reales');
            }

            $nodo = $r['nodo'] !== null ? ($porId[$r['nodo']] ?? null) : null;
            if ($r['tipo'] === 'agente') {
                $this->revisar($directorio->agenteDisponible((int) $r['id_agente']), "{$caso}: eligió un asistente apagado", 'reparto: asistente apagado no atiende');
                $this->revisar($nodo !== null && $nodo['tipo'] === NodosReparto::AGENTE_IA && (int) $nodo['datos']['id_agente'] === $r['id_agente'], "{$caso}: el asistente no sale de su paso", 'reparto: asistente correcto');
                if (! $lienzo['ciclo']) {
                    $this->revisar($r['nodo'] !== $desde, "{$caso}: el asistente se devolvió el chat a sí mismo", 'reparto: IA no se re-asigna');
                }
            }
            if ($r['tipo'] === 'flujo') {
                $this->revisar($directorio->personaActiva((int) $r['id_usuario']), "{$caso}: el flujo quedó sin persona activa", 'reparto: flujo con dueño humano');
                $esperado = isset($nodo['datos']['id_flujo']) && (int) $nodo['datos']['id_flujo'] > 0 ? (int) $nodo['datos']['id_flujo'] : null;
                $this->revisar($nodo !== null && ($r['id_flujo'] ?? null) === $esperado, "{$caso}: arrancó otro flujo distinto al del paso", 'reparto: flujo correcto');
            }
            if ($r['tipo'] === 'asesor') {
                $this->revisar($r['id_usuario'] !== null && $directorio->personaActiva((int) $r['id_usuario']), "{$caso}: el chat fue a alguien inactivo", 'reparto: persona activa');
            }
            if ($r['tipo'] === 'ninguno') {
                $this->revisar($directorio->respaldo(null) === null, "{$caso}: quedó sin nadie habiendo respaldo", 'reparto: siempre hay respaldo');
            }
        }
    }

    /** @return array{nodos: list<array>, conexiones: list<array>} */
    private function lienzoAlAzar(): array
    {
        $nodos = [['id' => 'inicio', 'tipo' => NodosReparto::INICIO, 'datos' => ['id_usuario_respaldo' => mt_rand(0, 1) ? mt_rand(1, 6) : null]]];
        $total = mt_rand(1, 14);
        for ($k = 1; $k <= $total; $k++) {
            $tipo = self::TIPOS_REPARTO[array_rand(self::TIPOS_REPARTO)];
            $nodos[] = ['id' => 'n' . $k, 'tipo' => $tipo, 'datos' => $this->datosReparto($tipo)];
        }

        $conexiones = [];
        $ciclo = false;
        foreach ($nodos as $pos => $nodo) {
            foreach (NodosReparto::salidas($nodo) as $salida) {
                if (mt_rand(1, 100) > 85 || count($nodos) < 2) {
                    continue;
                }
                $haciaAtras = mt_rand(1, 100) <= 10;
                $destino = $haciaAtras ? mt_rand(1, count($nodos) - 1) : mt_rand(min($pos + 1, count($nodos) - 1), count($nodos) - 1);
                if ($destino === 0 || $destino === $pos && ! $haciaAtras) {
                    continue;
                }
                $ciclo = $ciclo || $destino <= $pos;
                $conexiones[] = ['desde' => $nodo['id'], 'salida' => $salida, 'hacia' => $nodos[$destino]['id']];
            }
        }

        return ['nodos' => $nodos, 'conexiones' => $conexiones, 'ciclo' => $ciclo];
    }

    private function datosReparto(string $tipo): array
    {
        return match ($tipo) {
            NodosReparto::HORARIO => ['tramos' => array_map(fn (int $t): array => [
                'id' => 't' . $t,
                'dias' => array_values(array_filter(range(1, 7), static fn (): bool => (bool) mt_rand(0, 1))),
                'desde' => sprintf('%02d:00', mt_rand(0, 23)),
                'hasta' => sprintf('%02d:00', mt_rand(0, 23)),
            ], range(1, mt_rand(1, 3)))],
            NodosReparto::PALABRAS => ['palabras' => ['precio', 'envío', 'asesor']],
            NodosReparto::NUMERO => ['numeros' => array_values(array_filter([10, 11, 12], static fn (): bool => (bool) mt_rand(0, 1)))],
            NodosReparto::DIVIDIR => ['porcentaje_a' => mt_rand(1, 99)],
            NodosReparto::REPARTIR => ['id_grupo' => mt_rand(0, 1) ? mt_rand(1, 2) : null, 'estrategia' => Estrategia::EQUITATIVO, 'limite_chats' => mt_rand(0, 1) ? mt_rand(1, 5) : null],
            NodosReparto::PERSONA => ['id_usuario' => mt_rand(1, 6)],
            NodosReparto::AGENTE_IA => ['id_agente' => mt_rand(1, 4)],
            NodosReparto::FLUJO_BOT => ['id_usuario' => mt_rand(1, 6), 'id_flujo' => mt_rand(0, 1) ? mt_rand(1, 3) : null],
            default => [],
        };
    }

    /** Personas 1–4 activas (5 y 6 de baja). Grupo 1 = {1,2}, grupo 2 = {3}. Turnos: grupo 1 de día, grupo 2 de noche. */
    private function directorio(array $agentes): DirectorioReparto
    {
        return new class ($agentes) implements DirectorioReparto {
            public function __construct(private array $agentes)
            {
            }

            public function asesorDisponible(int $idUsuario): bool
            {
                return $idUsuario >= 1 && $idUsuario <= 4;
            }

            public function candidatos(?int $idGrupo): array
            {
                $ids = match ($idGrupo) {
                    1 => [1, 2],
                    2 => [3],
                    default => [1, 2, 3, 4],
                };

                return array_map(static fn (int $id): array => ['id' => $id, 'hoy' => $id, 'abiertas' => $id * 2, 'ultima' => null], $ids);
            }

            public function personaActiva(int $idUsuario): bool
            {
                return $idUsuario >= 1 && $idUsuario <= 4;
            }

            public function agenteDisponible(int $idAgente): bool
            {
                return $this->agentes[$idAgente] ?? false;
            }

            public function respaldo(?int $preferido): ?int
            {
                return $preferido !== null && $this->personaActiva($preferido) ? $preferido : 1;
            }

            public function gruposTurno(): array
            {
                return [
                    ['id' => 1, 'nombre' => 'Día', 'dias' => [1, 2, 3, 4, 5], 'desde' => '08:00', 'hasta' => '18:00'],
                    ['id' => 2, 'nombre' => 'Noche', 'dias' => [1, 2, 3, 4, 5, 6, 7], 'desde' => '18:00', 'hasta' => '08:00'],
                ];
            }
        };
    }

    private function situacion(DateTimeImmutable $ahora): array
    {
        return ['ahora' => $ahora, 'recurrente' => false, 'asesor_previo' => null, 'anuncio' => false, 'texto' => 'hola', 'azar' => 50];
    }

    // ───────────── flujos ─────────────

    /** Un flujo pide un dato y pasa a la IA: la IA es lo último, el flujo queda cerrado y no vuelve a hablar. */
    private function escenarioFlujoAIa(): void
    {
        $flujo = [
            'nodos' => [
                ['id' => 'inicio', 'tipo' => TiposNodo::INICIO, 'datos' => []],
                ['id' => 'saludo', 'tipo' => TiposNodo::MENSAJE, 'datos' => ['texto' => 'Hola {{nombre}}']],
                ['id' => 'que', 'tipo' => TiposNodo::PREGUNTA, 'datos' => ['texto' => '¿Qué buscas?', 'variable' => 'busca', 'validacion' => 'texto']],
                ['id' => 'ia', 'tipo' => TiposNodo::IA, 'datos' => ['texto' => 'Te atiende nuestro asistente', 'id_agente' => 2]],
            ],
            'conexiones' => [
                ['id' => 'c1', 'desde' => 'inicio', 'salida' => 'siguiente', 'hacia' => 'saludo'],
                ['id' => 'c2', 'desde' => 'saludo', 'salida' => 'siguiente', 'hacia' => 'que'],
                ['id' => 'c3', 'desde' => 'que', 'salida' => 'siguiente', 'hacia' => 'ia'],
            ],
        ];
        $validacion = (new ValidadorFlujo())->validar($flujo);
        $this->revisar($validacion['errores'] === [], 'El flujo con «Pasar a la IA» no se puede guardar: ' . json_encode($validacion['errores'], JSON_UNESCAPED_UNICODE), 'flujo: paso IA se guarda');

        $motor = new MotorFlujo();
        $ahora = new DateTimeImmutable('2026-12-14 10:00');
        $r = $motor->iniciar($flujo, ['nombre' => 'Ana'], $ahora);
        $this->revisar($r['estado']['estado'] === 'activa' && $r['estado']['nodo'] === 'que', 'El flujo no se detuvo a esperar la respuesta', 'flujo: espera respuesta');
        $r = $motor->continuar($flujo, $r['estado'], ['texto' => 'zapatillas'], $ahora);
        $ultimo = end($r['mensajes']);
        $this->revisar($r['estado']['estado'] === 'derivada' && ($ultimo['tipo'] ?? '') === 'ia' && ($ultimo['id_agente'] ?? null) === 2, 'El flujo no terminó pasando a la IA 2', 'flujo: pasa a la IA elegida');
        $this->revisar(($r['estado']['variables']['busca'] ?? '') === 'zapatillas', 'El dato del cliente se perdió antes de pasar a la IA', 'flujo: guarda el dato antes de la IA');
        $despues = $motor->continuar($flujo, $r['estado'], ['texto' => 'hola?'], $ahora);
        $this->revisar($despues['mensajes'] === [], 'El flujo volvió a hablar con la IA ya atendiendo', 'flujo: callado cuando atiende la IA');
    }

    /** Cada plantilla de la librería se guarda sin errores y aguanta respuestas al azar a toda hora. */
    private function plantillas(): void
    {
        $turnos = new class () implements TurnosEquipo {
            public function listar(): array
            {
                return [['dias' => [1, 2, 3, 4, 5], 'desde' => '09:00', 'hasta' => '18:00']];
            }
        };
        $motor = new MotorFlujo($turnos);

        foreach (PlantillasFlujo::todas() as $plantilla) {
            $flujo = $plantilla['definicion'];
            $caso = 'plantilla ' . $plantilla['clave'];
            $validacion = (new ValidadorFlujo())->validar($flujo);
            $this->revisar($validacion['errores'] === [], "{$caso}: el validador la rechaza: " . json_encode($validacion['errores'][0] ?? null, JSON_UNESCAPED_UNICODE), 'plantillas: se guardan sin errores');
            $sinFlecha = array_filter($validacion['avisos'], static fn (array $a): bool => str_contains($a['mensaje'], 'no está conectado'));
            $this->revisar($sinFlecha === [], "{$caso}: tiene pasos sueltos", 'plantillas: todos los pasos conectados');
            $this->revisar(isset(PlantillasFlujo::CATEGORIAS[$plantilla['categoria']]), "{$caso}: categoría desconocida", 'plantillas: categoría válida');

            $botones = [];
            foreach ($flujo['nodos'] as $nodo) {
                foreach (array_merge((array) ($nodo['datos']['botones'] ?? []), (array) ($nodo['datos']['opciones'] ?? [])) as $opcion) {
                    $botones[] = $opcion['id'];
                }
            }
            for ($vuelta = 0; $vuelta < 200; $vuelta++) {
                $ahora = new DateTimeImmutable('2026-12-14 00:00:00 +' . mt_rand(0, 7 * 24 * 60) . ' minutes');
                try {
                    $r = $motor->iniciar($flujo, ['nombre' => 'Ana', 'telefono' => '51999'], $ahora);
                    $this->revisarResultado("{$caso} al iniciar", $flujo, $r);
                    for ($turno = 0; $turno < 8 && in_array($r['estado']['estado'], ['activa', 'esperando'], true); $turno++) {
                        $r = $r['estado']['estado'] === 'esperando'
                            ? $motor->reanudar($flujo, $r['estado'], $ahora->modify('+1 day'))
                            : $motor->continuar($flujo, $r['estado'], [
                                'texto' => self::ENTRADAS[array_rand(self::ENTRADAS)],
                                'respuesta_id' => $botones !== [] && mt_rand(0, 3) > 0 ? $botones[array_rand($botones)] : null,
                            ], $ahora);
                        $this->revisarResultado("{$caso} turno {$turno}", $flujo, $r);
                    }
                    $this->revisar(in_array($r['estado']['estado'], ['terminada', 'derivada', 'activa'], true), "{$caso}: se quedó colgada en {$r['estado']['estado']}", 'plantillas: llegan a un final');
                } catch (\Throwable $e) {
                    $this->revisar(false, "{$caso}: se cayó con «{$e->getMessage()}»", 'plantillas: nunca se caen');
                }
            }
        }
    }

    private function flujoAlAzar(int $i): void
    {
        $flujo = $this->flujoGenerado();
        $motor = new MotorFlujo();
        $ahora = new DateTimeImmutable('2026-12-14 10:00');
        $caso = "flujo #{$i}";

        $validacion = (new ValidadorFlujo())->validar($flujo);
        $this->revisar($validacion['errores'] === [], "{$caso}: el validador lo rechaza: " . json_encode($validacion['errores'][0] ?? null, JSON_UNESCAPED_UNICODE), 'flujo: combinaciones válidas se guardan');

        try {
            $r = $motor->iniciar($flujo, ['nombre' => 'Ana', 'telefono' => '51999'], $ahora);
            $this->revisarResultado($caso . ' al iniciar', $flujo, $r);
            for ($turno = 0; $turno < 8; $turno++) {
                $estado = $r['estado'];
                if (in_array($estado['estado'], ['terminada', 'derivada'], true)) {
                    $callado = $motor->continuar($flujo, $estado, ['texto' => 'hola'], $ahora);
                    $this->revisar($callado['mensajes'] === [], "{$caso}: el flujo habló después de pasar el chat", 'flujo: no habla después de pasar');

                    return;
                }
                if ($estado['estado'] === 'esperando') {
                    $r = $motor->reanudar($flujo, $estado, $ahora->modify('+1 day'));
                } else {
                    $boton = mt_rand(0, 2);
                    $r = $motor->continuar($flujo, $estado, [
                        'texto' => self::ENTRADAS[array_rand(self::ENTRADAS)],
                        'respuesta_id' => $boton === 0 ? null : 'b' . $boton,
                    ], $ahora);
                }
                $this->revisarResultado("{$caso} turno {$turno}", $flujo, $r);
            }
        } catch (\Throwable $e) {
            $this->revisar(false, "{$caso}: se cayó con «{$e->getMessage()}» en " . basename($e->getFile()) . ':' . $e->getLine(), 'flujo: nunca se cae');
        }
    }

    private function revisarResultado(string $caso, array $flujo, array $r): void
    {
        $estado = $r['estado'];
        $tipos = array_column($r['mensajes'], 'tipo');
        $ia = array_keys($tipos, 'ia', true);
        $asignar = array_keys($tipos, 'asignar', true);
        $porId = array_column($flujo['nodos'], null, 'id');

        $this->revisar(in_array($estado['estado'], ['activa', 'esperando', 'terminada', 'derivada'], true), "{$caso}: estado raro {$estado['estado']}", 'flujo: estado conocido');
        $this->revisar(count($ia) <= 1 && count($asignar) <= 1 && ! ($ia !== [] && $asignar !== []), "{$caso}: pasó el chat a dos a la vez", 'flujo: un solo traspaso');
        if ($ia !== []) {
            $this->revisar($ia[0] === count($tipos) - 1, "{$caso}: mandó mensajes después de pasar a la IA", 'flujo: la IA es lo último');
            $this->revisar($estado['estado'] === 'derivada' && $estado['nodo'] === null && $estado['reanudar_en'] === null, "{$caso}: el flujo siguió vivo tras pasar a la IA", 'flujo: cierra al pasar a la IA');
        }
        if ($asignar !== []) {
            $this->revisar($estado['estado'] === 'derivada', "{$caso}: pasó a un asesor sin cerrar", 'flujo: cierra al pasar a asesor');
        }
        if (in_array($estado['estado'], ['terminada', 'derivada'], true)) {
            $this->revisar($estado['nodo'] === null && $estado['reanudar_en'] === null, "{$caso}: cerró pero dejó algo agendado", 'flujo: cerrado sin pendientes');
        }
        if ($estado['estado'] === 'activa') {
            $tipo = $porId[$estado['nodo']]['tipo'] ?? '';
            $this->revisar(TiposNodo::esperaRespuesta($tipo), "{$caso}: quedó activo en un paso que no pregunta ({$tipo})", 'flujo: espera solo donde pregunta');
        }
        if ($estado['estado'] === 'esperando') {
            $tipo = $porId[$estado['nodo']]['tipo'] ?? '';
            $this->revisar(in_array($tipo, [TiposNodo::ESPERA, TiposNodo::PROGRAMADO], true) && (int) $estado['reanudar_en'] > 0, "{$caso}: esperando sin hora para seguir", 'flujo: espera con hora');
        }
    }

    /** @return array{nodos: list<array>, conexiones: list<array>} */
    private function flujoGenerado(): array
    {
        $nodos = [['id' => 'inicio', 'tipo' => TiposNodo::INICIO, 'datos' => []]];
        $total = mt_rand(1, 12);
        for ($k = 1; $k <= $total; $k++) {
            $tipo = self::TIPOS_FLUJO[array_rand(self::TIPOS_FLUJO)];
            $nodos[] = ['id' => 'p' . $k, 'tipo' => $tipo, 'datos' => $this->datosFlujo($tipo)];
        }

        $conexiones = [];
        $n = 0;
        foreach ($nodos as $pos => $nodo) {
            if ($pos === count($nodos) - 1) {
                break;
            }
            foreach (TiposNodo::salidas($nodo) as $salida) {
                if ($nodo['tipo'] !== TiposNodo::INICIO && mt_rand(1, 100) > 85) {
                    continue;
                }
                $destino = $nodo['tipo'] === TiposNodo::INICIO ? 1 : mt_rand($pos + 1, count($nodos) - 1);
                $conexiones[] = ['id' => 'c' . (++$n), 'desde' => $nodo['id'], 'salida' => $salida, 'hacia' => $nodos[$destino]['id']];
            }
        }

        return ['nodos' => $nodos, 'conexiones' => $conexiones];
    }

    private function datosFlujo(string $tipo): array
    {
        return match ($tipo) {
            TiposNodo::MENSAJE => ['texto' => 'Hola {{nombre}}', 'media' => 'ninguno'],
            TiposNodo::BOTONES => ['texto' => 'Elige', 'botones' => [['id' => 'b1', 'titulo' => 'Uno'], ['id' => 'b2', 'titulo' => 'Dos']], 'timeout_min' => mt_rand(0, 1) * 30],
            TiposNodo::PREGUNTA => ['texto' => '¿Tu dato?', 'variable' => 'dato', 'validacion' => ['texto', 'numero', 'email'][mt_rand(0, 2)]],
            TiposNodo::CONDICION => ['variable' => 'dato', 'operador' => ['no_vacio', 'vacio', 'contiene'][mt_rand(0, 2)], 'valor' => '4'],
            TiposNodo::DIVIDIR => ['porcentaje_a' => mt_rand(1, 99)],
            TiposNodo::VARIABLE => ['variable' => 'marca', 'valor' => 'x'],
            TiposNodo::TEMPERATURA => ['valor' => TiposNodo::TEMPERATURAS[mt_rand(0, 2)]],
            TiposNodo::ASESOR => ['texto' => 'Te paso con {{asesor}}', 'asignar' => 'mantener', 'asesor_id' => 0],
            TiposNodo::IA => ['texto' => mt_rand(0, 1) ? 'Te atiende nuestro asistente' : '', 'id_agente' => mt_rand(0, 1) ? mt_rand(1, 3) : null],
            TiposNodo::FIN => ['texto' => 'Gracias'],
            TiposNodo::ESPERA => mt_rand(0, 1)
                ? ['cuando' => 'despues', 'cantidad' => mt_rand(1, 5), 'unidad' => 'segundos']
                : ['cuando' => 'despues', 'cantidad' => mt_rand(1, 3), 'unidad' => 'horas'],
            default => [],
        };
    }

    private function revisar(bool $bien, string $falla, string $regla): void
    {
        $this->casos++;
        $this->conteo[$regla] = ($this->conteo[$regla] ?? 0) + 1;
        if (! $bien) {
            $this->fallas[] = $falla;
        }
    }
}
