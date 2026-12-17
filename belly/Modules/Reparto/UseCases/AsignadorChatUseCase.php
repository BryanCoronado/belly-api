<?php

namespace Belly\Reparto\UseCases;

use Belly\Reparto\Domain\MotorReparto;
use Belly\Reparto\Domain\NodosReparto;
use Belly\Reparto\Services\DirectorioEmpresa;
use Belly\Reparto\Services\RepartoRepositorio;
use Belly\Services\ModulosPlan;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Decide quién atiende un chat nuevo siguiendo el lienzo de llegada que armó la empresa:
 * un asesor, un agente de IA o, si nadie puede, la persona de respaldo.
 */
class AsignadorChatUseCase
{
    private RepartoRepositorio $repositorio;

    public function __construct(?RepartoRepositorio $repositorio = null)
    {
        $this->repositorio = $repositorio ?? new RepartoRepositorio();
    }

    /**
     * @param array{recurrente?: bool, asesor_previo?: ?int, anuncio?: bool, texto?: string, ahora?: DateTimeImmutable, azar?: int, id_app?: int} $contexto
     * @param string|null $desdeNodo seguir el lienzo desde este paso (un agente de IA que pasa el chat a una persona)
     * @param array<string, mixed>|null $definicion lienzo a usar en lugar del guardado (pruebas desde el editor)
     * @return array{tipo: string, id_usuario: ?int, id_agente: ?int, nodo: ?string, motivo: string, ruta: list<string>, pasos: list<string>}
     */
    public function decidir(int $idEmpresa, array $contexto, ?string $desdeNodo = null, ?string $salida = null, ?array $definicion = null): array
    {
        $situacion = [
            'ahora' => $contexto['ahora'] ?? new DateTimeImmutable('now', new DateTimeZone(config('App')->appTimezone)),
            'recurrente' => (bool) ($contexto['recurrente'] ?? false),
            'asesor_previo' => isset($contexto['asesor_previo']) ? (int) $contexto['asesor_previo'] : null,
            'anuncio' => (bool) ($contexto['anuncio'] ?? false),
            'texto' => (string) ($contexto['texto'] ?? ''),
            'id_app' => (int) ($contexto['id_app'] ?? 0),
        ];
        if (isset($contexto['azar'])) {
            $situacion['azar'] = (int) $contexto['azar'];
        }

        if ($definicion === null && ! ModulosPlan::permite($idEmpresa, 'reparto')) {
            return $this->sinLienzo($idEmpresa, $situacion, $desdeNodo !== null);
        }

        $resultado = MotorReparto::decidir(
            $definicion ?? $this->repositorio->definicion($idEmpresa),
            $situacion,
            new DirectorioEmpresa($idEmpresa, $this->repositorio),
            $desdeNodo,
            $salida
        );

        if (($resultado['tipo'] ?? '') === 'agente' && ! ModulosPlan::permite($idEmpresa, 'ia')) {
            $resultado['tipo'] = 'asesor';
            $resultado['id_usuario'] = $this->respaldo($idEmpresa);
            $resultado['id_agente'] = null;
            $resultado['motivo'] = ModulosPlan::mensaje('ia');
        }

        return $resultado;
    }

    /**
     * Sin el lienzo de reparto: el asistente IA si el plan lo tiene, si no el asesor de siempre.
     *
     * @param array{ahora: DateTimeImmutable, recurrente: bool, asesor_previo: ?int, anuncio: bool, texto: string} $situacion
     * @return array{tipo: string, id_usuario: ?int, id_agente: ?int, nodo: ?string, motivo: string, ruta: list<string>, pasos: list<string>}
     */
    private function sinLienzo(int $idEmpresa, array $situacion, bool $forzarHumano): array
    {
        if (! $forzarHumano && ModulosPlan::permite($idEmpresa, 'ia')) {
            $idAgente = $this->agentePorDefecto($idEmpresa);
            if ($idAgente !== null) {
                return [
                    'tipo' => 'agente',
                    'id_usuario' => null,
                    'id_agente' => $idAgente,
                    'nodo' => null,
                    'motivo' => 'El asistente IA atiende este chat.',
                    'ruta' => [],
                    'pasos' => [],
                ];
            }
        }

        $previo = (int) ($situacion['asesor_previo'] ?? 0);

        return [
            'tipo' => 'asesor',
            'id_usuario' => $previo > 0 ? $previo : $this->respaldo($idEmpresa),
            'id_agente' => null,
            'nodo' => null,
            'motivo' => 'Tu plan no incluye el reparto automático.',
            'ruta' => [],
            'pasos' => [],
        ];
    }

    private function agentePorDefecto(int $idEmpresa): ?int
    {
        if (! db_connect()->tableExists('agente_ia')) {
            return null;
        }

        $fila = db_connect()->table('agente_ia')
            ->select('id')
            ->where('id_empresa', $idEmpresa)
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->orderBy('id', 'ASC')
            ->get()->getRowArray();

        return $fila !== null ? (int) $fila['id'] : null;
    }

    /** La persona de respaldo del lienzo (o el primer administrador) para cuando el camino no termina en nadie. */
    public function respaldo(int $idEmpresa): ?int
    {
        $preferido = null;
        foreach ($this->repositorio->definicion($idEmpresa)['nodos'] ?? [] as $nodo) {
            if (($nodo['tipo'] ?? '') === NodosReparto::INICIO && isset($nodo['datos']['id_usuario_respaldo'])) {
                $preferido = (int) $nodo['datos']['id_usuario_respaldo'];
            }
        }

        return (new DirectorioEmpresa($idEmpresa, $this->repositorio))->respaldo($preferido);
    }
}
