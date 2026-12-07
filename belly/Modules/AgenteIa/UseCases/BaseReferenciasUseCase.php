<?php

namespace Belly\AgenteIa\UseCases;

use Belly\AgenteIa\Domain\ConfigHerramientas;
use Belly\AgenteIa\Domain\ContextoAtencion;
use Belly\AgenteIa\Domain\Identificador;
use Belly\AgenteIa\Services\AgenteRepositorio;
use Belly\AgenteIa\Services\RepositorioHerramientas;
use DomainException;

/**
 * La base con la que el asistente identifica lo que busca el cliente (p. ej. placa → marca, modelo, año, motor),
 * lo que no encontró y quedó por registrar, y el resumen que ve el vendedor al recibir un chat.
 */
class BaseReferenciasUseCase
{
    private const MAX_FILAS_IMPORTAR = 20000;
    private const MAX_BYTES_IMPORTAR = 8 * 1024 * 1024;
    private const MAX_DATOS = 15;
    private const ESTADOS = ['pendiente', 'registrado', 'descartado'];

    private RepositorioHerramientas $datos;
    private AgenteRepositorio $agentes;

    public function __construct(?RepositorioHerramientas $datos = null, ?AgenteRepositorio $agentes = null)
    {
        $this->datos = $datos ?? new RepositorioHerramientas();
        $this->agentes = $agentes ?? new AgenteRepositorio();
    }

    /** @return array<string, mixed> */
    public function referencias(mixed $busqueda, mixed $pagina): array
    {
        $idEmpresa = $this->idEmpresa();
        $q = mb_substr(trim(is_scalar($busqueda) ? (string) $busqueda : ''), 0, 80);

        return $this->datos->listarReferencias($idEmpresa, $q, max(1, (int) $pagina)) + [
            'por_pagina' => RepositorioHerramientas::POR_PAGINA,
            'campos' => $this->campos($idEmpresa),
        ];
    }

    /** @param array<string, mixed> $d */
    public function guardarReferencia(array $d): void
    {
        $idEmpresa = $this->idEmpresa();
        $campos = array_column($this->campos($idEmpresa), null, 'clave');
        $campo = ConfigHerramientas::clave((string) ($d['campo'] ?? ''));
        if (! isset($campos[$campo]) || $campos[$campo]['tipo'] !== 'identificador') {
            throw new DomainException('Elige con qué se identifica (por ejemplo placa o VIN). Configúralo en las herramientas del asistente.');
        }
        $valor = $this->valorValido($campos[$campo], (string) ($d['valor'] ?? ''));
        $this->datos->guardarReferencia($idEmpresa, $campo, $valor, $this->datosLimpios($d['datos'] ?? [], $campo));
    }

    public function eliminarReferencia(int $id): void
    {
        $this->datos->eliminarReferencia($this->idEmpresa(), $id);
    }

    /**
     * Importa un CSV (separado por comas, punto y coma o tabulaciones) cuya primera fila son los títulos.
     * Cada columna de identificador (placa, VIN…) crea un registro con los datos del resto de columnas.
     *
     * @return array{nuevos: int, actualizados: int, errores: int, detalle_errores: list<string>}
     */
    public function importar(mixed $csv): array
    {
        $idEmpresa = $this->idEmpresa();
        $texto = is_string($csv) ? $csv : '';
        if (trim($texto) === '') {
            throw new DomainException('El archivo está vacío.');
        }
        if (strlen($texto) > self::MAX_BYTES_IMPORTAR) {
            throw new DomainException('El archivo es muy grande (máximo 8 MB). Divídelo en partes.');
        }
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto) ?? $texto;
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
        }

        $campos = $this->campos($idEmpresa);
        $porNombre = [];
        foreach ($campos as $campo) {
            $porNombre[$campo['clave']] = $campo;
            $porNombre[ConfigHerramientas::clave($campo['etiqueta'])] = $campo;
        }

        $primera = strtok($texto, "\n") ?: '';
        $separador = array_search(max($c = [',' => substr_count($primera, ','), ';' => substr_count($primera, ';'), "\t" => substr_count($primera, "\t")]), $c, true) ?: ',';
        $archivo = fopen('php://temp', 'r+');
        fwrite($archivo, $texto);
        rewind($archivo);

        $titulos = [];
        foreach (fgetcsv($archivo, 0, $separador, '"', '') ?: [] as $titulo) {
            $clave = ConfigHerramientas::clave((string) $titulo);
            $titulos[] = isset($porNombre[$clave]) ? $porNombre[$clave]['clave'] : $clave;
        }
        $columnasId = array_values(array_filter($titulos, static fn (string $t): bool => isset($porNombre[$t]) && $porNombre[$t]['tipo'] === 'identificador'));
        if ($columnasId === []) {
            fclose($archivo);
            $nombres = implode(', ', array_column(array_filter($campos, static fn (array $c): bool => $c['tipo'] === 'identificador'), 'etiqueta'));
            throw new DomainException($nombres !== ''
                ? "La primera fila debe tener los títulos y al menos una columna llamada: {$nombres}."
                : 'Primero configura en las herramientas del asistente con qué se identifica (por ejemplo placa o VIN).');
        }

        $resultado = ['nuevos' => 0, 'actualizados' => 0, 'errores' => 0, 'detalle_errores' => []];
        $linea = 1;
        $db = db_connect();
        $db->transStart();
        while (($fila = fgetcsv($archivo, 0, $separador, '"', '')) !== false) {
            $linea++;
            if ($linea - 1 > self::MAX_FILAS_IMPORTAR) {
                $resultado['detalle_errores'][] = 'Se importaron solo las primeras ' . self::MAX_FILAS_IMPORTAR . ' filas.';
                break;
            }
            $valores = [];
            foreach ($titulos as $i => $clave) {
                $valor = trim((string) ($fila[$i] ?? ''));
                if ($clave !== '' && $valor !== '') {
                    $valores[$clave] = $valor;
                }
            }
            if ($valores === []) {
                continue;
            }

            $ids = [];
            foreach ($columnasId as $clave) {
                if (! isset($valores[$clave])) {
                    continue;
                }
                $normal = Identificador::normalizar($valores[$clave], $porNombre[$clave]['formato']);
                if (Identificador::valido($normal, $porNombre[$clave]['formato'])) {
                    $ids[$clave] = $normal;
                } else {
                    $resultado['errores']++;
                    if (count($resultado['detalle_errores']) < 8) {
                        $resultado['detalle_errores'][] = "Fila {$linea}: {$porNombre[$clave]['etiqueta']} «{$valores[$clave]}» no es válida.";
                    }
                }
            }
            foreach ($ids as $clave => $valor) {
                $datos = $this->datosLimpios(array_merge($valores, $ids), $clave);
                $this->datos->guardarReferencia($idEmpresa, $clave, $valor, $datos) ? $resultado['nuevos']++ : $resultado['actualizados']++;
            }
        }
        $db->transComplete();
        fclose($archivo);

        return $resultado;
    }

    /** @return list<array<string, mixed>> */
    public function pendientes(mixed $estado): array
    {
        $estado = in_array($estado, self::ESTADOS, true) ? $estado : 'pendiente';

        return $this->datos->listarPendientes($this->idEmpresa(), $estado);
    }

    /** Pasa un pendiente a la base con los datos que completó el equipo. @param array<string, mixed> $d */
    public function registrarPendiente(int $id, array $d): void
    {
        $idEmpresa = $this->idEmpresa();
        $pendiente = $this->datos->pendiente($idEmpresa, $id);
        if ($pendiente === null) {
            throw new DomainException('No encontramos ese pendiente.');
        }
        $campos = array_column($this->campos($idEmpresa), null, 'clave');
        $datos = $this->datosLimpios(array_merge($pendiente['datos'], is_array($d['datos'] ?? null) ? $d['datos'] : []), '');
        $datos[$pendiente['campo']] = $pendiente['valor'];

        $guardados = 0;
        foreach ($campos as $clave => $campo) {
            if ($campo['tipo'] !== 'identificador' || ! isset($datos[$clave])) {
                continue;
            }
            $normal = Identificador::normalizar($datos[$clave], $campo['formato']);
            if (Identificador::valido($normal, $campo['formato'])) {
                $this->datos->guardarReferencia($idEmpresa, $clave, $normal, array_diff_key($datos, [$clave => true]));
                $guardados++;
            }
        }
        if ($guardados === 0) {
            $this->datos->guardarReferencia($idEmpresa, $pendiente['campo'], $pendiente['valor'], array_diff_key($datos, [$pendiente['campo'] => true]));
        }
        $this->datos->cambiarPendiente($idEmpresa, $id, 'registrado');
    }

    public function descartarPendiente(int $id): void
    {
        $idEmpresa = $this->idEmpresa();
        if ($this->datos->pendiente($idEmpresa, $id) === null) {
            throw new DomainException('No encontramos ese pendiente.');
        }
        $this->datos->cambiarPendiente($idEmpresa, $id, 'descartado');
    }

    /**
     * Lo que el asistente supo del cliente y, si pasó el chat, el pedido. Lo ve cualquier asesor con acceso al chat.
     *
     * @return array<string, mixed>|null
     */
    public function resumenConversacion(int $idConversacion): ?array
    {
        $idEmpresa = $this->idEmpresa();
        $sesion = $this->agentes->ultimaSesion($idEmpresa, $idConversacion);
        if ($sesion === null) {
            return null;
        }
        $contexto = ContextoAtencion::limpiar($sesion['contexto'] ?? null);
        $config = ConfigHerramientas::normalizar($sesion['herramientas'] ?? null);
        $resumen = ContextoAtencion::resumen($contexto, $config['campos']);
        if ($resumen['datos'] === [] && $resumen['cotizados'] === [] && $resumen['pedido'] === null && $resumen['busca'] === null) {
            return null;
        }

        return array_merge($resumen, [
            'agente' => (string) ($sesion['agente'] ?? 'Asistente'),
            'estado' => (string) $sesion['estado'],
            'motivo' => $resumen['motivo'] ?? $sesion['motivo_traspaso'],
            'actualizado' => $sesion['updated_at'] ?? $sesion['created_at'],
        ]);
    }

    // ───────────── internos ─────────────

    /** Campos que piden los asistentes de la empresa (sin repetir). @return list<array<string, mixed>> */
    private function campos(int $idEmpresa): array
    {
        $campos = [];
        foreach ($this->agentes->agentes($idEmpresa) as $agente) {
            foreach ($agente['herramientas']['campos'] as $campo) {
                $campos[$campo['clave']] ??= $campo;
            }
        }

        return array_values($campos);
    }

    /** @param array<string, mixed> $campo */
    private function valorValido(array $campo, string $valor): string
    {
        $normal = Identificador::normalizar($valor, $campo['formato']);
        if (! Identificador::valido($normal, $campo['formato'])) {
            throw new DomainException("{$campo['etiqueta']} «{$valor}» no tiene un formato válido.");
        }

        return $normal;
    }

    /** @return array<string, string> */
    private function datosLimpios(mixed $datos, string $sin): array
    {
        $limpios = [];
        foreach (is_array($datos) ? $datos : [] as $clave => $valor) {
            $clave = ConfigHerramientas::clave((string) $clave);
            $valor = is_scalar($valor) ? mb_substr(trim((string) $valor), 0, 120) : '';
            if ($clave !== '' && $clave !== $sin && $valor !== '' && count($limpios) < self::MAX_DATOS) {
                $limpios[$clave] = $valor;
            }
        }

        return $limpios;
    }

    private function idEmpresa(): int
    {
        helper('vip2system');
        $id = id_empresa_sesion();
        if ($id === null) {
            throw new DomainException('No se pudo identificar tu empresa.');
        }

        return $id;
    }
}
