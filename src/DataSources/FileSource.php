<?php
/**
 * Conector unificado para archivos y feeds estructurados:
 * - CSV (delimitador configurable)
 * - Excel (.xlsx / .xls vía PhpSpreadsheet o lector nativo .xlsx con ZipArchive/SimpleXML)
 * - JSON (con ruta de nodo raíz opcional)
 * - XML (con protección XXE)
 * - Serialized PHP Arrays (estrictamente con allowed_classes => false)
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

final class FileSource extends AbstractDataSource
{
    public function getType(): string
    {
        return 'file';
    }

    public function testConnection(array $config): array
    {
        try {
            $result = $this->fetch($config, ['limit' => 5]);
            return [
                'ok'      => true,
                'message' => sprintf(
                    __('Fuente validada correctamente (%d columnas, %d filas detectadas).', 'tablaswp'),
                    count($result['columns']),
                    $result['total']
                ),
            ];
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function fetch(array $config, array $context = []): array
    {
        $format = sanitize_key((string) ($config['format'] ?? ($context['table']['table_type'] ?? 'csv')));
        $source = (string) ($config['source'] ?? $config['file_path'] ?? $config['url'] ?? '');

        $rows = match ($format) {
            'csv'        => $this->parseCsv($this->readSourceContent($source), $config),
            'excel'      => $this->parseExcel($source, $config),
            'json'       => $this->parseJson($this->readSourceContent($source), $config),
            'xml'        => $this->parseXml($this->readSourceContent($source), $config),
            'serialized' => $this->parseSerialized($this->readSourceContent($source)),
            default      => throw new RuntimeException(sprintf(__('Formato de archivo no soportado: %s', 'tablaswp'), $format)),
        };

        $total = count($rows);
        if (isset($context['limit']) && (int) $context['limit'] > 0) {
            $rows = array_slice($rows, 0, (int) $context['limit']);
        }

        return [
            'columns' => $this->inferColumns($rows),
            'rows'    => $rows,
            'total'   => $total,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<int, array<string, mixed>>
     */
    private function parseCsv(string $content, array $config): array
    {
        $delimiter = (string) ($config['delimiter'] ?? ',');
        if (!in_array($delimiter, [',', ';', "\t", '|'], true)) {
            $delimiter = ',';
        }

        // Eliminar BOM UTF-8 si existe.
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            throw new RuntimeException(__('No se pudo abrir el buffer temporal para CSV.', 'tablaswp'));
        }

        fwrite($handle, $content);
        rewind($handle);

        $headers = fgetcsv($handle, 0, $delimiter, '"', '\\');
        if (!is_array($headers) || $headers === []) {
            fclose($handle);
            return [];
        }

        $headers = array_map(static fn($h, $i): string => trim((string) $h) !== '' ? trim((string) $h) : 'col_' . ($i + 1), $headers, array_keys($headers));

        $rows = [];
        while (($line = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            if ($line === [null] || $line === []) {
                continue;
            }
            $row = [];
            foreach ($headers as $idx => $header) {
                $row[$header] = $line[$idx] ?? '';
            }
            $rows[] = $row;
        }

        fclose($handle);
        return $rows;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<int, array<string, mixed>>
     */
    private function parseExcel(string $source, array $config): array
    {
        $local_file = $this->resolveExcelFilePath($source);
        $sheet_idx  = max(0, (int) ($config['sheet_index'] ?? 0));

        // 1. Usar PhpSpreadsheet si está instalado vía Composer (soporta .xlsx y .xls).
        if (class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($local_file);
            $sheet       = $spreadsheet->getSheet($sheet_idx);
            $raw_rows    = $sheet->toArray(null, true, true, false);
            return $this->matrixToAssocRows($raw_rows);
        }

        // 2. Fallback nativo seguro para .xlsx usando ZipArchive + SimpleXML.
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException(__('Instala phpoffice/phpspreadsheet o habilita la extensión PHP ZipArchive para leer archivos Excel.', 'tablaswp'));
        }

        $zip = new \ZipArchive();
        if ($zip->open($local_file) !== true) {
            throw new RuntimeException(__('No se pudo abrir el archivo Excel (.xlsx). Para archivos .xls antiguos instala phpoffice/phpspreadsheet.', 'tablaswp'));
        }

        $shared_strings = [];
        $shared_xml     = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($shared_xml)) {
            $sx = simplexml_load_string($shared_xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            if ($sx !== false) {
                foreach ($sx->si as $si) {
                    $text = '';
                    if (isset($si->t)) {
                        $text = (string) $si->t;
                    } elseif (isset($si->r)) {
                        foreach ($si->r as $run) {
                            $text .= (string) $run->t;
                        }
                    }
                    $shared_strings[] = $text;
                }
            }
        }

        $sheet_xml = $zip->getFromName('xl/worksheets/sheet' . ($sheet_idx + 1) . '.xml');
        $zip->close();

        if (!is_string($sheet_xml)) {
            throw new RuntimeException(__('No se encontró la hoja solicitada dentro del archivo .xlsx.', 'tablaswp'));
        }

        $xml = simplexml_load_string($sheet_xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        if ($xml === false || !isset($xml->sheetData)) {
            return [];
        }

        $matrix = [];
        foreach ($xml->sheetData->row as $row_node) {
            $row_vals = [];
            foreach ($row_node->c as $cell) {
                $type  = (string) ($cell['t'] ?? '');
                $value = isset($cell->v) ? (string) $cell->v : '';
                if ($type === 's') {
                    $value = $shared_strings[(int) $value] ?? '';
                } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                    $value = (string) $cell->is->t;
                }
                $row_vals[] = $value;
            }
            $matrix[] = $row_vals;
        }

        return $this->matrixToAssocRows($matrix);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<int, array<string, mixed>>
     */
    private function parseJson(string $content, array $config): array
    {
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new RuntimeException(__('El contenido JSON no es válido.', 'tablaswp'));
        }

        $root_path = trim((string) ($config['root_path'] ?? ''));
        if ($root_path !== '') {
            foreach (explode('.', $root_path) as $segment) {
                if (is_array($decoded) && array_key_exists($segment, $decoded)) {
                    $decoded = $decoded[$segment];
                } else {
                    return [];
                }
            }
        }

        if (!is_array($decoded)) {
            return [];
        }

        $rows = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $flat = [];
            foreach ($item as $k => $v) {
                $flat[(string) $k] = is_scalar($v) || $v === null ? ($v ?? '') : wp_json_encode($v);
            }
            $rows[] = $flat;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<int, array<string, mixed>>
     */
    private function parseXml(string $content, array $config): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml  = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            throw new RuntimeException(__('El documento XML no es válido.', 'tablaswp'));
        }

        $node_name = sanitize_key((string) ($config['row_node'] ?? ''));
        $children  = $node_name !== '' ? $xml->xpath('//' . $node_name) : $xml->children();
        if (!is_iterable($children)) {
            return [];
        }

        $rows = [];
        foreach ($children as $child) {
            $json = wp_json_encode($child);
            $arr  = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($arr)) {
                continue;
            }
            $flat = [];
            foreach ($arr as $k => $v) {
                if ($k === '@attributes') {
                    continue;
                }
                $flat[(string) $k] = is_scalar($v) ? (string) $v : (is_array($v) && $v === [] ? '' : (string) wp_json_encode($v));
            }
            if ($flat !== []) {
                $rows[] = $flat;
            }
        }

        return $rows;
    }

    /**
     * Deserializa arrays PHP bloqueando estrictamente la instanciación de objetos (anti-Object Injection).
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseSerialized(string $content): array
    {
        $data = @unserialize(trim($content), ['allowed_classes' => false]);
        if (!is_array($data)) {
            throw new RuntimeException(__('El archivo Serialized PHP Array no es válido.', 'tablaswp'));
        }

        $rows = [];
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }
            $flat = [];
            foreach ($item as $k => $v) {
                $flat[(string) $k] = is_scalar($v) || $v === null ? ($v ?? '') : (string) wp_json_encode($v);
            }
            $rows[] = $flat;
        }

        return $rows;
    }

    /**
     * @param array<int, array<int, mixed>> $matrix
     * @return array<int, array<string, mixed>>
     */
    private function matrixToAssocRows(array $matrix): array
    {
        if ($matrix === []) {
            return [];
        }

        $header_row = array_shift($matrix);
        if (!is_array($header_row)) {
            return [];
        }

        $headers = [];
        foreach (array_values($header_row) as $i => $h) {
            $label     = trim((string) $h);
            $headers[] = $label !== '' ? $label : 'col_' . ($i + 1);
        }

        $rows = [];
        foreach ($matrix as $line) {
            if (!is_array($line)) {
                continue;
            }
            $vals = array_values($line);
            $row  = [];
            $has_value = false;
            foreach ($headers as $idx => $h) {
                $val     = $vals[$idx] ?? '';
                $row[$h] = $val;
                if ($val !== '' && $val !== null) {
                    $has_value = true;
                }
            }
            if ($has_value) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Resuelve un archivo Excel local dentro de wp-content/uploads o descarga uno remoto a un temporal seguro.
     */
    private function resolveExcelFilePath(string $source): string
    {
        $source = trim($source);
        if (preg_match('/^https?:\/\//i', $source) === 1) {
            $bytes = $this->readSourceContent($source);
            $tmp   = wp_tempnam('tablaswp_excel.xlsx');
            file_put_contents($tmp, $bytes);
            return $tmp;
        }

        $uploads  = wp_upload_dir();
        $base_dir = realpath((string) ($uploads['basedir'] ?? ''));
        $resolved = realpath($source);

        if ($base_dir === false || $resolved === false || !str_starts_with($resolved, $base_dir)) {
            throw new RuntimeException(__('Acceso denegado al archivo Excel fuera de wp-content/uploads.', 'tablaswp'));
        }

        return $resolved;
    }
}
