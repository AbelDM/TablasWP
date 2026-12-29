<?php
/**
 * Conector SQL / MySQL sobre la base de datos local de WordPress.
 *
 * Incluye constructor visual de consultas (builder) y validación estricta de
 * solo lectura (SELECT) para prevenir SQL Injection o mutaciones no autorizadas.
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

final class SqlSource extends AbstractDataSource
{
    /**
     * Palabras clave prohibidas en consultas SQL de solo lectura.
     *
     * @var string[]
     */
    private const FORBIDDEN_KEYWORDS = [
        'INSERT',
        'UPDATE',
        'DELETE',
        'DROP',
        'ALTER',
        'TRUNCATE',
        'CREATE',
        'REPLACE',
        'GRANT',
        'REVOKE',
        'EXEC',
        'EXECUTE',
        'CALL',
        'INTO OUTFILE',
        'INTO DUMPFILE',
        'LOAD_FILE',
        'BENCHMARK',
        'SLEEP',
    ];

    public function getType(): string
    {
        return 'sql';
    }

    public function testConnection(array $config): array
    {
        try {
            $result = $this->fetch($config, ['limit' => 5]);
            return [
                'ok'      => true,
                'message' => sprintf(
                    __('Consulta SQL válida (%d columnas detectadas).', 'tablaswp'),
                    count($result['columns'])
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
        global $wpdb;

        $sql = !empty($config['builder']) && is_array($config['builder'])
            ? $this->compileVisualBuilder($config['builder'])
            : trim((string) ($config['query'] ?? ''));

        $sql = $this->validateReadOnlySql($sql);

        $limit = isset($context['limit']) && (int) $context['limit'] > 0
            ? min(10000, (int) $context['limit'])
            : 5000;

        if (preg_match('/\bLIMIT\s+\d+/i', $sql) !== 1) {
            $sql .= ' LIMIT ' . $limit;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Validated strictly as read-only SELECT above.
        $results = $wpdb->get_results($sql, ARRAY_A);

        if ($wpdb->last_error !== '') {
            throw new RuntimeException(__('Error SQL: ', 'tablaswp') . sanitize_text_field($wpdb->last_error));
        }

        $rows = is_array($results) ? $results : [];

        return [
            'columns' => $this->inferColumns($rows),
            'rows'    => $rows,
            'total'   => count($rows),
        ];
    }

    /**
     * Compila de forma segura una definición del Constructor Visual de Consultas SQL.
     *
     * @param array<string, mixed> $builder
     */
    public function compileVisualBuilder(array $builder): string
    {
        global $wpdb;

        $table = $this->sanitizeIdentifier((string) ($builder['table'] ?? ''));
        if ($table === '') {
            throw new RuntimeException(__('Selecciona una tabla válida en el constructor visual SQL.', 'tablaswp'));
        }

        $cols_raw = is_array($builder['columns'] ?? null) ? $builder['columns'] : ['*'];
        $cols     = [];
        foreach ($cols_raw as $col) {
            $c = trim((string) $col);
            if ($c === '*') {
                $cols[] = '*';
            } else {
                $safe = $this->sanitizeIdentifier($c);
                if ($safe !== '') {
                    $cols[] = "`{$safe}`";
                }
            }
        }
        if ($cols === []) {
            $cols = ['*'];
        }

        $sql = 'SELECT ' . implode(', ', $cols) . " FROM `{$table}`";

        // Condiciones WHERE parametrizadas con $wpdb->prepare().
        $where_clauses = [];
        $allowed_ops   = ['=', '!=', '>', '>=', '<', '<=', 'LIKE'];

        if (!empty($builder['where']) && is_array($builder['where'])) {
            foreach ($builder['where'] as $cond) {
                if (!is_array($cond)) {
                    continue;
                }
                $col = $this->sanitizeIdentifier((string) ($cond['column'] ?? ''));
                $op  = strtoupper(trim((string) ($cond['operator'] ?? '=')));
                $val = (string) ($cond['value'] ?? '');

                if ($col === '' || !in_array($op, $allowed_ops, true)) {
                    continue;
                }

                $where_clauses[] = $wpdb->prepare("`{$col}` {$op} %s", $val);
            }
        }

        if ($where_clauses !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where_clauses);
        }

        if (!empty($builder['order_by'])) {
            $order_col = $this->sanitizeIdentifier((string) $builder['order_by']);
            $order_dir = strtoupper((string) ($builder['order_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            if ($order_col !== '') {
                $sql .= " ORDER BY `{$order_col}` {$order_dir}";
            }
        }

        if (!empty($builder['limit'])) {
            $sql .= ' LIMIT ' . min(10000, max(1, (int) $builder['limit']));
        }

        return $sql;
    }

    /**
     * Valida estrictamente que la consulta sea un único SELECT sin sentencias destructivas.
     */
    private function validateReadOnlySql(string $sql): string
    {
        $sql = rtrim(trim($sql), ';');
        if ($sql === '') {
            throw new RuntimeException(__('La consulta SQL no puede estar vacía.', 'tablaswp'));
        }

        // Bloquear múltiples sentencias separadas por punto y coma o comentarios sospechosos.
        if (str_contains($sql, ';') || str_contains($sql, '--') || str_contains($sql, '/*')) {
            throw new RuntimeException(__('No se permiten múltiples sentencias ni comentarios en la consulta SQL.', 'tablaswp'));
        }

        if (preg_match('/^\s*SELECT\b/i', $sql) !== 1) {
            throw new RuntimeException(__('Por seguridad, solo se permiten consultas de lectura SELECT.', 'tablaswp'));
        }

        foreach (self::FORBIDDEN_KEYWORDS as $keyword) {
            if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/i', $sql) === 1) {
                throw new RuntimeException(
                    sprintf(__('Palabra clave SQL no permitida por seguridad: %s', 'tablaswp'), $keyword)
                );
            }
        }

        return $sql;
    }

    private function sanitizeIdentifier(string $identifier): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_]/', '', trim($identifier));
        return is_string($clean) ? $clean : '';
    }
}
