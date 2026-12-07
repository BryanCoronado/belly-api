<?php

namespace Belly\Services;

use DomainException;
use ZipArchive;

/**
 * Lee la primera hoja de un Excel (.xlsx) o un CSV (separado por coma, punto y coma o tabulación)
 * y la devuelve como filas de texto. Sin dependencias: el .xlsx es un zip con XML.
 */
class HojaCalculo
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_XML = 60 * 1024 * 1024;

    /** @return list<list<string>> */
    public static function desdeArchivo(string $ruta, string $nombre = ''): array
    {
        if (! is_file($ruta)) {
            throw new DomainException('No llegó el archivo.');
        }
        if (filesize($ruta) > self::MAX_BYTES) {
            throw new DomainException('El archivo es muy grande (máximo 8 MB). Divídelo en partes.');
        }
        $extension = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        if ($extension === 'xls') {
            throw new DomainException('Ese es el Excel antiguo (.xls). Ábrelo y guárdalo como .xlsx o CSV.');
        }
        $inicio = (string) file_get_contents($ruta, false, null, 0, 4);
        if (str_starts_with($inicio, "PK\x03\x04")) {
            return self::xlsx($ruta);
        }

        return self::desdeTexto((string) file_get_contents($ruta));
    }

    /** @return list<list<string>> */
    public static function desdeTexto(string $texto): array
    {
        if (strlen($texto) > self::MAX_BYTES) {
            throw new DomainException('El archivo es muy grande (máximo 8 MB). Divídelo en partes.');
        }
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto) ?? $texto;
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
        }
        if (trim($texto) === '') {
            throw new DomainException('El archivo está vacío.');
        }

        $primera = strtok($texto, "\n") ?: '';
        $conteo = [',' => substr_count($primera, ','), ';' => substr_count($primera, ';'), "\t" => substr_count($primera, "\t")];
        $separador = array_search(max($conteo), $conteo, true) ?: ',';

        $archivo = fopen('php://temp', 'r+');
        fwrite($archivo, $texto);
        rewind($archivo);
        $filas = [];
        while (($fila = fgetcsv($archivo, 0, $separador, '"', '')) !== false) {
            $filas[] = array_map(static fn ($v): string => trim((string) $v), $fila);
        }
        fclose($archivo);

        return self::sinVacias($filas);
    }

    /** @return list<list<string>> */
    private static function xlsx(string $ruta): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new DomainException('El servidor no puede leer Excel. Guárdalo como CSV e inténtalo de nuevo.');
        }
        $zip = new ZipArchive();
        if ($zip->open($ruta) !== true) {
            throw new DomainException('No se pudo abrir el Excel. Guárdalo de nuevo como .xlsx o CSV.');
        }

        try {
            $hoja = self::rutaPrimeraHoja($zip);
            $textos = self::textosCompartidos($zip);
            $xml = self::xml($zip, $hoja);
            if ($xml === null) {
                throw new DomainException('El Excel no tiene hojas con datos.');
            }

            $filas = [];
            foreach ($xml->sheetData->row ?? [] as $fila) {
                $numero = (int) ($fila['r'] ?? 0);
                while ($numero > 0 && count($filas) < $numero - 1 && count($filas) < 100_000) {
                    $filas[] = [];
                }
                $valores = [];
                $siguiente = 0;
                foreach ($fila->c as $celda) {
                    $columna = isset($celda['r']) ? self::columna((string) $celda['r']) : $siguiente;
                    $siguiente = $columna + 1;
                    if ($columna > 200) {
                        continue;
                    }
                    $valores[$columna] = self::valorCelda($celda, $textos);
                }
                if ($valores === []) {
                    $filas[] = [];
                    continue;
                }
                $linea = array_fill(0, max(array_keys($valores)) + 1, '');
                foreach ($valores as $i => $v) {
                    $linea[$i] = $v;
                }
                $filas[] = $linea;
            }
        } finally {
            $zip->close();
        }

        return self::sinVacias($filas);
    }

    private static function rutaPrimeraHoja(ZipArchive $zip): string
    {
        $libro = self::xml($zip, 'xl/workbook.xml');
        $relaciones = self::xml($zip, 'xl/_rels/workbook.xml.rels');
        if ($libro !== null && $relaciones !== null && isset($libro->sheets->sheet[0])) {
            $id = (string) ($libro->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            foreach ($relaciones->Relationship as $rel) {
                if ((string) $rel['Id'] === $id) {
                    $destino = ltrim((string) $rel['Target'], '/');

                    return str_starts_with($destino, 'xl/') ? $destino : 'xl/' . $destino;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @return list<string> */
    private static function textosCompartidos(ZipArchive $zip): array
    {
        $xml = self::xml($zip, 'xl/sharedStrings.xml');
        if ($xml === null) {
            return [];
        }
        $textos = [];
        foreach ($xml->si as $si) {
            $textos[] = self::textoRico($si);
        }

        return $textos;
    }

    /** @param list<string> $textos */
    private static function valorCelda(\SimpleXMLElement $celda, array $textos): string
    {
        $tipo = (string) ($celda['t'] ?? 'n');
        if ($tipo === 'inlineStr') {
            return trim(self::textoRico($celda->is));
        }
        $valor = (string) ($celda->v ?? '');
        if ($tipo === 's') {
            return trim($textos[(int) $valor] ?? '');
        }
        if ($tipo === 'b') {
            return $valor === '1' ? 'sí' : 'no';
        }
        if ($tipo === 'n' && is_numeric($valor) && str_contains($valor, '.')) {
            return rtrim(rtrim(number_format((float) $valor, 6, '.', ''), '0'), '.');
        }

        return trim($valor);
    }

    private static function textoRico(?\SimpleXMLElement $nodo): string
    {
        if ($nodo === null) {
            return '';
        }
        if (isset($nodo->t)) {
            return (string) $nodo->t;
        }
        $texto = '';
        foreach ($nodo->r as $parte) {
            $texto .= (string) $parte->t;
        }

        return $texto;
    }

    /** «C12» → 2. */
    private static function columna(string $referencia): int
    {
        $letras = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $referencia));
        $n = 0;
        foreach (str_split($letras) as $letra) {
            $n = $n * 26 + (ord($letra) - 64);
        }

        return max(0, $n - 1);
    }

    private static function xml(ZipArchive $zip, string $nombre): ?\SimpleXMLElement
    {
        $info = $zip->statName($nombre);
        if ($info === false) {
            return null;
        }
        if ($info['size'] > self::MAX_XML) {
            throw new DomainException('El Excel es muy grande. Divídelo en partes.');
        }
        $contenido = $zip->getFromName($nombre);
        if ($contenido === false || $contenido === '') {
            return null;
        }
        $xml = simplexml_load_string($contenido, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);

        return $xml === false ? null : $xml;
    }

    /**
     * Quita las filas vacías del final. Las del medio se quedan para que el número de fila coincida con el del archivo.
     *
     * @param list<list<string>> $filas
     * @return list<list<string>>
     */
    private static function sinVacias(array $filas): array
    {
        while ($filas !== [] && implode('', end($filas)) === '') {
            array_pop($filas);
        }
        if ($filas === []) {
            throw new DomainException('El archivo está vacío.');
        }

        return $filas;
    }

    public static function vacia(array $fila): bool
    {
        return implode('', $fila) === '';
    }
}
