<?php

namespace Belly\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Se puede sobrescribir en .env con:
 *   plataforma.idEmpresaOperadora = 4
 *   plataforma.urlPublicaApi = https://api.tudominio.com
 *   plataforma.urlPublicaTienda = https://app.tudominio.com
 *   plataforma.diasGracia = 3
 */
class Plataforma extends BaseConfig
{
    /** Días que tiene una empresa para pagar un cobro antes de que se suspenda la cuenta. */
    public const DIAS_GRACIA = 3;

    public int $idEmpresaOperadora = 0;

    /** URL HTTPS pública del API: Meta la usa para llamar al webhook. Vacío = base_url(). */
    public string $urlPublicaApi = '';

    public function idOperadora(): int
    {
        $valor = env('plataforma.idEmpresaOperadora');
        if ($valor !== null && $valor !== '') {
            $id = (int) $valor;
            if ($id > 0) {
                return $id;
            }
        }
        if ($this->idEmpresaOperadora > 0) {
            return $this->idEmpresaOperadora;
        }

        try {
            $fila = db_connect()->table('usuario')
                ->select('id_empresa')
                ->where('operador', 1)
                ->where('deleted_at', null)
                ->orderBy('id', 'ASC')
                ->get()
                ->getRowArray();

            return (int) ($fila['id_empresa'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function diasGracia(): int
    {
        $valor = env('plataforma.diasGracia');
        if ($valor !== null && $valor !== '' && is_numeric($valor)) {
            return max(0, min(30, (int) $valor));
        }

        return self::DIAS_GRACIA;
    }

    public function urlApi(): string
    {
        $url = trim($this->urlPublicaApi) !== '' ? $this->urlPublicaApi : base_url();

        return rtrim($url, '/');
    }

    public function urlTienda(): string
    {
        $valor = env('plataforma.urlPublicaTienda');
        $url = is_string($valor) ? trim($valor) : '';

        return rtrim($url, '/');
    }
}
