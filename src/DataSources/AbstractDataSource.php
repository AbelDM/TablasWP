<?php
/**
 * Clase base abstracta para conectores de fuentes de datos.
 *
 * Provee utilidades compartidas de inferencia de columnas, normalización de filas
 * y validación anti-SSRF / anti-Path-Traversal para URLs y archivos locales.
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

abstract class AbstractDataSource implements DataSourceInterface
{
    /**
     * Infiere el esquema de columnas a partir de las filas obtenidas.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    protected function inferColumns(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $headers = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (array_keys($row) as $key) {
                $str_key = (string) $key;
                if (!isset($headers[$str_key])) {
                    $headers[$str_key] = [];
                }
                if ($row[$key] !== null && $row[$key] !== '') {
                    $headers[$str_key][] = $row[$key];
                }
            }
        }

        $columns  = [];
        $position = 0;
        foreach ($headers as $orig => $samples) {
            $type      = $this->detectColumnType($samples);
            $columns[] = [
                'orig_header'    => sanitize_text_field($orig),
                'display_header' => sanitize_text_field(ucfirst(str_replace(['_', '-'], ' ', $orig))),
                'column_type'    => $type,
                'position'       => $position++,
                'visible'        => true,
                'sortable'       => true,
                'searchable'     => true,
                'filterable'     => true,
                'filter_type'    => in_array($type, ['int', 'float'], true) ? 'number_range' : ($type === 'date' ? 'date_range' : 'text'),
                'editable'       => true,
                'editor_type'    => $type === 'email' ? 'email' : ($type === 'link' ? 'url' : 'text'),
            ];
        }

        return $columns;
    }

    /**
     * Detecta el tipo de dato predominante a partir de muestras de una columna.
     *
     * @param array<int, mixed> $samples
     */
    protected function detectColumnType(array $samples): string
    {
        if ($samples === []) {
            return 'string';
        }

        $counts = [
            'int'    => 0,
            'float'  => 0,
            'email'  => 0,
            'image'  => 0,
            'link'   => 0,
            'date'   => 0,
            'string' => 0,
        ];

        foreach ($samples as $val) {
            if (is_int($val) || (is_string($val) && preg_match('/^-?\d+$/', trim($val)) === 1)) {
                $counts['int']++;
            } elseif (is_float($val) || (is_string($val) && is_numeric(str_replace(',', '.', trim($val))))) {
                $counts['float']++;
            } elseif (is_string($val) && filter_var(trim($val), FILTER_VALIDATE_EMAIL) !== false) {
                $counts['email']++;
            } elseif (is_string($val) && preg_match('/^https?:\/\/.+\.(png|jpe?g|gif|webp|svg)(\?.*)?$/i', trim($val)) === 1) {
                $counts['image']++;
            } elseif (is_string($val) && filter_var(trim($val), FILTER_VALIDATE_URL) !== false) {
                $counts['link']++;
            } elseif (is_string($val) && preg_match('/^\d{4}-\d{2}-\d{2}([\sT]\d{2}:\d{2}(:\d{2})?)?$/', trim($val)) === 1) {
                $counts['date']++;
            } else {
                $counts['string']++;
            }
        }

        $total = count($samples);
        foreach (['int', 'float', 'email', 'image', 'link', 'date'] as $candidate) {
            if (($counts[$candidate] / $total) >= 0.8) {
                return $candidate;
            }
        }

        return 'string';
    }

    /**
     * Lee contenido de una URL remota (con protección SSRF nativa de WP) o archivo dentro de wp-content/uploads.
     */
    protected function readSourceContent(string $source): string
    {
        $source = trim($source);
        if ($source === '') {
            throw new RuntimeException(__('La ruta o URL de la fuente de datos está vacía.', 'tablaswp'));
        }

        if (preg_match('/^https?:\/\//i', $source) === 1) {
            $response = wp_safe_remote_get(esc_url_raw($source), [
                'timeout'     => 20,
                'redirection' => 3,
                'sslverify'   => true,
            ]);

            if (is_wp_error($response)) {
                throw new RuntimeException($response->get_error_message());
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            if ($code < 200 || $code >= 300) {
                throw new RuntimeException(sprintf(__('No se pudo descargar la fuente remota (HTTP %d).', 'tablaswp'), $code));
            }

            return wp_remote_retrieve_body($response);
        }

        // Seguridad: restringir archivos locales estrictamente al directorio de subidas de WordPress.
        $uploads  = wp_upload_dir();
        $base_dir = realpath((string) ($uploads['basedir'] ?? ''));
        $resolved = realpath($source);

        if ($base_dir === false || $resolved === false || !str_starts_with($resolved, $base_dir)) {
            throw new RuntimeException(__('Acceso denegado: el archivo local debe residir dentro del directorio de subidas de WordPress.', 'tablaswp'));
        }

        if (!is_readable($resolved)) {
            throw new RuntimeException(__('El archivo local no es legible.', 'tablaswp'));
        }

        $content = file_get_contents($resolved);
        if ($content === false) {
            throw new RuntimeException(__('No se pudo leer el contenido del archivo.', 'tablaswp'));
        }

        return $content;
    }
}
