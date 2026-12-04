<?php

namespace Belly\Services;

/**
 * Convierte el precio del plan (guardado en una sola moneda) a la moneda
 * del país con el que se registró la empresa. Usa la API pública de
 * https://open.er-api.com y guarda el tipo de cambio unas horas.
 */
class CambioMoneda
{
    private const URL = 'https://open.er-api.com/v6/latest/';

    /** Código telefónico del registro → moneda ISO. */
    private const MONEDA = [
        '593' => 'USD',
        '591' => 'BOB',
        '595' => 'PYG',
        '598' => 'UYU',
        '502' => 'GTQ',
        '503' => 'USD',
        '504' => 'HNL',
        '505' => 'NIO',
        '506' => 'CRC',
        '507' => 'USD',
        '51' => 'PEN',
        '57' => 'COP',
        '52' => 'MXN',
        '54' => 'ARS',
        '56' => 'CLP',
        '58' => 'VES',
        '55' => 'BRL',
        '53' => 'CUP',
        '34' => 'EUR',
        '1' => 'USD',
    ];

    /** @param array<string, mixed> $plan */
    public function aplicarPlan(array $plan, int $idEmpresa): array
    {
        return $this->aplicarMoneda($plan, $this->monedaDeEmpresa($idEmpresa));
    }

    /**
     * Vista previa del dueño: el código es el del teléfono del país (51, 57, 52…).
     *
     * @param array<string, mixed> $plan
     */
    public function aplicarCodigoPais(array $plan, string $codigoPais): array
    {
        $codigo = preg_replace('/\D/', '', $codigoPais) ?? '';
        $destino = self::MONEDA[$codigo] ?? 'PEN';

        return $this->aplicarMoneda($plan, $destino);
    }

    /** @param array<string, mixed> $pago */
    public function aplicarPago(array $pago, int $idEmpresa): array
    {
        $destino = $this->monedaDeEmpresa($idEmpresa);
        $origen = $this->codigoMoneda((string) ($pago['moneda'] ?? 'PEN'));
        $convertido = $this->convertir((float) ($pago['monto'] ?? 0), $origen, $destino);
        if ($convertido === null) {
            return $pago;
        }

        $pago['monto_local'] = $convertido;
        $pago['moneda_local'] = $destino;

        return $pago;
    }

    public function monedaDeEmpresa(int $idEmpresa): string
    {
        return self::MONEDA[$this->codigoDeEmpresa($idEmpresa)] ?? 'PEN';
    }

    public function codigoDeEmpresa(int $idEmpresa): string
    {
        if ($idEmpresa <= 0) {
            return '51';
        }

        $db = db_connect();
        if ($db->fieldExists('codigo_pais', 'empresa')) {
            $fila = $db->table('empresa')->select('codigo_pais')->where('id', $idEmpresa)->get()->getRowArray();
            $guardado = preg_replace('/\D/', '', (string) ($fila['codigo_pais'] ?? '')) ?? '';
            if ($guardado !== '' && isset(self::MONEDA[$guardado])) {
                return $guardado;
            }
        }

        $celular = $db->table('usuario u')
            ->select('p.celular')
            ->join('usuario_perfil p', 'p.id_usuario = u.id', 'left')
            ->where('u.id_empresa', $idEmpresa)
            ->where('u.deleted_at', null)
            ->orderBy('u.sudo', 'DESC')
            ->orderBy('u.id', 'ASC')
            ->get()
            ->getRowArray();

        return $this->codigoDesdeTelefono((string) ($celular['celular'] ?? '')) ?? '51';
    }

    /** @param array<string, mixed> $plan */
    private function aplicarMoneda(array $plan, string $destino): array
    {
        $origen = $this->codigoMoneda((string) ($plan['moneda'] ?? 'PEN'));
        $convertido = $this->convertir((float) ($plan['precio_mensual'] ?? 0), $origen, $destino);
        if ($convertido === null) {
            return $plan;
        }

        $plan['precio_local'] = $convertido;
        $plan['moneda_local'] = $destino;

        return $plan;
    }

    /**
     * El mismo precio en los países que más se registran, para que el dueño lo vea antes de guardar.
     *
     * @return list<array{codigo: string, pais: string, moneda: string, monto: float|null}>
     */
    public function vistas(float $monto, string $origen): array
    {
        $paises = [
            '51' => 'Perú',
            '52' => 'México',
            '57' => 'Colombia',
            '56' => 'Chile',
            '54' => 'Argentina',
            '55' => 'Brasil',
            '593' => 'Ecuador',
            '1' => 'Estados Unidos',
            '34' => 'España',
        ];
        $salida = [];
        foreach ($paises as $codigo => $nombre) {
            $moneda = self::MONEDA[$codigo];
            $salida[] = [
                'codigo' => $codigo,
                'pais' => $nombre,
                'moneda' => $moneda,
                'monto' => $this->convertir($monto, $origen, $moneda),
            ];
        }

        return $salida;
    }

    public function convertir(float $monto, string $desde, string $hacia): ?float
    {
        $desde = $this->codigoMoneda($desde);
        $hacia = $this->codigoMoneda($hacia);
        if ($monto <= 0 || $desde === $hacia) {
            return round(max(0, $monto), 2);
        }

        $tasa = $this->tasas($desde)[$hacia] ?? null;
        if ($tasa === null || $tasa <= 0) {
            return null;
        }

        return round($monto * $tasa, 2);
    }

    /** @return array<string, float> */
    private function tasas(string $base): array
    {
        $clave = 'cambio-moneda-' . $base;
        $cache = cache($clave);
        if (is_array($cache) && $cache !== []) {
            return $cache;
        }

        $ch = curl_init(self::URL . rawurlencode($base));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $crudo = curl_exec($ch);
        curl_close($ch);

        $json = is_string($crudo) ? json_decode($crudo, true) : null;
        if (! is_array($json) || ($json['result'] ?? '') !== 'success' || ! is_array($json['rates'] ?? null)) {
            return [];
        }

        $tasas = [$base => 1.0];
        foreach ($json['rates'] as $moneda => $valor) {
            $tasas[strtoupper((string) $moneda)] = (float) $valor;
        }
        cache()->save($clave, $tasas, 6 * 3600);

        return $tasas;
    }

    private function codigoDesdeTelefono(string $telefono): ?string
    {
        $digitos = preg_replace('/\D/', '', $telefono) ?? '';
        if ($digitos === '') {
            return null;
        }

        $codigos = array_keys(self::MONEDA);
        usort($codigos, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($codigos as $codigo) {
            if (str_starts_with($digitos, $codigo)) {
                return $codigo;
            }
        }

        return null;
    }

    private function codigoMoneda(string $moneda): string
    {
        $moneda = strtoupper(substr(trim($moneda), 0, 3));

        return $moneda !== '' ? $moneda : 'PEN';
    }
}
