<?php
/**
 * Repositorio CRUD para tablas (wp_tablaswp_tables) y columnas (wp_tablaswp_columns).
 *
 * Todas las consultas utilizan $wpdb->prepare() y validación estricta de tipos.
 *
 * @package TablasWP\Tables
 */

declare(strict_types=1);

namespace TablasWP\Tables;

if (!defined('ABSPATH')) {
    exit;
}

final class TableRepository
{
    private \wpdb $wpdb;
    private string $tables_table;
    private string $columns_table;
    private string $rows_table;
    private string $charts_table;

    public function __construct(?\wpdb $wpdb = null)
    {
        global $wpdb;
        $this->wpdb          = $wpdb;
        $this->tables_table  = $this->wpdb->prefix . 'tablaswp_tables';
        $this->columns_table = $this->wpdb->prefix . 'tablaswp_columns';
        $this->rows_table    = $this->wpdb->prefix . 'tablaswp_rows';
        $this->charts_table  = $this->wpdb->prefix . 'tablaswp_charts';
    }

    /**
     * Lista tablas con paginación y búsqueda opcional.
     *
     * @param array<string, mixed> $args
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(array $args = []): array
    {
        $page     = max(1, (int) ($args['page'] ?? 1));
        $per_page = min(100, max(1, (int) ($args['per_page'] ?? 20)));
        $offset   = ($page - 1) * $per_page;
        $search   = isset($args['search']) ? sanitize_text_field((string) $args['search']) : '';
        $type     = isset($args['table_type']) ? sanitize_key((string) $args['table_type']) : '';
        $status   = isset($args['status']) ? sanitize_key((string) $args['status']) : '';

        $where  = ['1=1'];
        $params = [];

        if ($search !== '') {
            $like     = '%' . $this->wpdb->esc_like($search) . '%';
            $where[]  = '(title LIKE %s OR slug LIKE %s)';
            $params[] = $like;
            $params[] = $like;
        }

        if ($type !== '') {
            $where[]  = 'table_type = %s';
            $params[] = $type;
        }

        if ($status !== '') {
            $where[]  = 'status = %s';
            $params[] = $status;
        }

        $where_sql = implode(' AND ', $where);

        $count_sql = "SELECT COUNT(*) FROM {$this->tables_table} WHERE {$where_sql}";
        $total     = $params !== []
            ? (int) $this->wpdb->get_var($this->wpdb->prepare($count_sql, ...$params))
            : (int) $this->wpdb->get_var($count_sql);

        $query_sql = "SELECT * FROM {$this->tables_table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
        $rows      = $this->wpdb->get_results(
            $this->wpdb->prepare($query_sql, ...array_merge($params, [$per_page, $offset])),
            ARRAY_A
        );

        $items = is_array($rows) ? array_map([$this, 'hydrateTable'], $rows) : [];

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * Obtiene una tabla por ID (incluyendo sus columnas ordenadas).
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id, bool $with_columns = true): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $row = $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM {$this->tables_table} WHERE id = %d LIMIT 1", $id),
            ARRAY_A
        );

        if (!is_array($row)) {
            return null;
        }

        $table = $this->hydrateTable($row);
        if ($with_columns) {
            $table['columns'] = $this->getColumns($id);
        }

        return $table;
    }

    /**
     * Obtiene una tabla por su slug único.
     *
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug, bool $with_columns = true): ?array
    {
        $slug = sanitize_title($slug);
        if ($slug === '') {
            return null;
        }

        $row = $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM {$this->tables_table} WHERE slug = %s LIMIT 1", $slug),
            ARRAY_A
        );

        if (!is_array($row)) {
            return null;
        }

        $table = $this->hydrateTable($row);
        if ($with_columns) {
            $table['columns'] = $this->getColumns((int) $table['id']);
        }

        return $table;
    }

    /**
     * Crea una nueva tabla y opcionalmente sus columnas iniciales.
     *
     * @param array<string, mixed> $data
     * @return int ID de la tabla creada (0 en caso de error)
     */
    public function create(array $data): int
    {
        $title = sanitize_text_field((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = __('Tabla sin título', 'tablaswp');
        }

        $slug = $this->generateUniqueSlug((string) ($data['slug'] ?? $title));
        $uuid = wp_generate_uuid4();

        $insert = [
            'uuid'             => $uuid,
            'title'            => $title,
            'slug'             => $slug,
            'table_type'       => sanitize_key((string) ($data['table_type'] ?? 'simple')),
            'source_config'    => $this->encodeJson($data['source_config'] ?? []),
            'mysql_table_name' => isset($data['mysql_table_name']) ? sanitize_key((string) $data['mysql_table_name']) : null,
            'server_side'      => !empty($data['server_side']) ? 1 : 0,
            'editable'         => !empty($data['editable']) ? 1 : 0,
            'inline_editing'   => !empty($data['inline_editing']) ? 1 : 0,
            'user_only_rows'   => !empty($data['user_only_rows']) ? 1 : 0,
            'user_id_column'   => isset($data['user_id_column']) ? sanitize_text_field((string) $data['user_id_column']) : null,
            'allowed_roles'    => $this->encodeJson($data['allowed_roles'] ?? []),
            'skin'             => sanitize_key((string) ($data['skin'] ?? 'material')),
            'responsive'       => isset($data['responsive']) ? (!empty($data['responsive']) ? 1 : 0) : 1,
            'auto_refresh'     => max(0, (int) ($data['auto_refresh'] ?? 0)),
            'cache_ttl'        => max(0, (int) ($data['cache_ttl'] ?? 0)),
            'settings'         => $this->encodeJson($data['settings'] ?? []),
            'status'           => sanitize_key((string) ($data['status'] ?? 'published')),
            'created_by'       => get_current_user_id(),
        ];

        $result = $this->wpdb->insert(
            $this->tables_table,
            $insert,
            ['%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d']
        );

        if ($result === false) {
            return 0;
        }

        $table_id = (int) $this->wpdb->insert_id;

        if (!empty($data['columns']) && is_array($data['columns'])) {
            $this->saveColumns($table_id, $data['columns']);
        }

        return $table_id;
    }

    /**
     * Actualiza la configuración de una tabla existente.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        if ($id <= 0) {
            return false;
        }

        $update  = [];
        $formats = [];

        $string_fields = [
            'title'            => static fn($v) => sanitize_text_field((string) $v),
            'table_type'       => static fn($v) => sanitize_key((string) $v),
            'mysql_table_name' => static fn($v) => sanitize_key((string) $v),
            'user_id_column'   => static fn($v) => sanitize_text_field((string) $v),
            'skin'             => static fn($v) => sanitize_key((string) $v),
            'status'           => static fn($v) => sanitize_key((string) $v),
        ];

        foreach ($string_fields as $field => $sanitizer) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $sanitizer($data[$field]);
                $formats[]      = '%s';
            }
        }

        if (array_key_exists('slug', $data) && is_string($data['slug']) && $data['slug'] !== '') {
            $update['slug'] = $this->generateUniqueSlug($data['slug'], $id);
            $formats[]      = '%s';
        }

        $int_fields = ['server_side', 'editable', 'inline_editing', 'user_only_rows', 'responsive', 'auto_refresh', 'cache_ttl'];
        foreach ($int_fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = in_array($field, ['auto_refresh', 'cache_ttl'], true)
                    ? max(0, (int) $data[$field])
                    : (!empty($data[$field]) ? 1 : 0);
                $formats[]      = '%d';
            }
        }

        $json_fields = ['source_config', 'allowed_roles', 'settings'];
        foreach ($json_fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $this->encodeJson($data[$field]);
                $formats[]      = '%s';
            }
        }

        if ($update !== []) {
            $res = $this->wpdb->update($this->tables_table, $update, ['id' => $id], $formats, ['%d']);
            if ($res === false) {
                return false;
            }
        }

        if (isset($data['columns']) && is_array($data['columns'])) {
            $this->saveColumns($id, $data['columns']);
        }

        return true;
    }

    /**
     * Elimina una tabla y en cascada sus columnas, filas y gráficos asociados.
     */
    public function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $this->wpdb->delete($this->columns_table, ['table_id' => $id], ['%d']);
        $this->wpdb->delete($this->rows_table, ['table_id' => $id], ['%d']);
        $this->wpdb->delete($this->charts_table, ['table_id' => $id], ['%d']);

        $deleted = $this->wpdb->delete($this->tables_table, ['id' => $id], ['%d']);

        return $deleted !== false && $deleted > 0;
    }

    /**
     * Obtiene todas las columnas de una tabla ordenadas por posición.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getColumns(int $table_id): array
    {
        $rows = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT * FROM {$this->columns_table} WHERE table_id = %d ORDER BY position ASC, id ASC",
                $table_id
            ),
            ARRAY_A
        );

        if (!is_array($rows)) {
            return [];
        }

        return array_map([$this, 'hydrateColumn'], $rows);
    }

    /**
     * Reemplaza/sincroniza la definición de columnas de una tabla.
     *
     * @param array<int, array<string, mixed>> $columns
     */
    public function saveColumns(int $table_id, array $columns): void
    {
        $this->wpdb->delete($this->columns_table, ['table_id' => $table_id], ['%d']);

        foreach (array_values($columns) as $index => $col) {
            if (!is_array($col)) {
                continue;
            }

            $orig = sanitize_text_field((string) ($col['orig_header'] ?? ('col_' . ($index + 1))));
            $disp = sanitize_text_field((string) ($col['display_header'] ?? $orig));

            $this->wpdb->insert(
                $this->columns_table,
                [
                    'table_id'          => $table_id,
                    'orig_header'       => $orig,
                    'display_header'    => $disp,
                    'column_type'       => sanitize_key((string) ($col['column_type'] ?? 'string')),
                    'position'          => isset($col['position']) ? (int) $col['position'] : $index,
                    'visible'           => isset($col['visible']) ? (!empty($col['visible']) ? 1 : 0) : 1,
                    'sortable'          => isset($col['sortable']) ? (!empty($col['sortable']) ? 1 : 0) : 1,
                    'searchable'        => isset($col['searchable']) ? (!empty($col['searchable']) ? 1 : 0) : 1,
                    'filterable'        => isset($col['filterable']) ? (!empty($col['filterable']) ? 1 : 0) : 1,
                    'filter_type'       => sanitize_key((string) ($col['filter_type'] ?? 'text')),
                    'editable'          => isset($col['editable']) ? (!empty($col['editable']) ? 1 : 0) : 1,
                    'editor_type'       => sanitize_key((string) ($col['editor_type'] ?? 'text')),
                    'width'             => isset($col['width']) ? sanitize_text_field((string) $col['width']) : null,
                    'css_class'         => isset($col['css_class']) ? sanitize_text_field((string) $col['css_class']) : null,
                    'formula'           => isset($col['formula']) ? sanitize_textarea_field((string) $col['formula']) : null,
                    'calc_total'        => isset($col['calc_total']) ? strtoupper(sanitize_key((string) $col['calc_total'])) : null,
                    'conditional_rules' => $this->encodeJson($col['conditional_rules'] ?? []),
                    'responsive_hide'   => $this->encodeJson($col['responsive_hide'] ?? []),
                    'settings'          => $this->encodeJson($col['settings'] ?? []),
                ],
                ['%d', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
            );
        }
    }

    /**
     * Genera un slug único en la tabla wp_tablaswp_tables.
     */
    private function generateUniqueSlug(string $base, int $exclude_id = 0): string
    {
        $slug = sanitize_title($base);
        if ($slug === '') {
            $slug = 'tabla-' . wp_generate_password(6, false, false);
        }

        $candidate = $slug;
        $counter   = 2;

        while ($this->slugExists($candidate, $exclude_id)) {
            $candidate = $slug . '-' . $counter;
            $counter++;
        }

        return $candidate;
    }

    private function slugExists(string $slug, int $exclude_id = 0): bool
    {
        if ($exclude_id > 0) {
            $count = (int) $this->wpdb->get_var(
                $this->wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->tables_table} WHERE slug = %s AND id != %d",
                    $slug,
                    $exclude_id
                )
            );
        } else {
            $count = (int) $this->wpdb->get_var(
                $this->wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->tables_table} WHERE slug = %s",
                    $slug
                )
            );
        }

        return $count > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateTable(array $row): array
    {
        return [
            'id'               => (int) $row['id'],
            'uuid'             => (string) $row['uuid'],
            'title'            => (string) $row['title'],
            'slug'             => (string) $row['slug'],
            'table_type'       => (string) $row['table_type'],
            'source_config'    => $this->decodeJson($row['source_config'] ?? null),
            'mysql_table_name' => $row['mysql_table_name'] !== null ? (string) $row['mysql_table_name'] : null,
            'server_side'      => (bool) $row['server_side'],
            'editable'         => (bool) $row['editable'],
            'inline_editing'   => (bool) $row['inline_editing'],
            'user_only_rows'   => (bool) $row['user_only_rows'],
            'user_id_column'   => $row['user_id_column'] !== null ? (string) $row['user_id_column'] : null,
            'allowed_roles'    => $this->decodeJson($row['allowed_roles'] ?? null),
            'skin'             => (string) $row['skin'],
            'responsive'       => (bool) $row['responsive'],
            'auto_refresh'     => (int) $row['auto_refresh'],
            'cache_ttl'        => (int) $row['cache_ttl'],
            'settings'         => $this->decodeJson($row['settings'] ?? null),
            'status'           => (string) $row['status'],
            'created_by'       => (int) $row['created_by'],
            'created_at'       => (string) $row['created_at'],
            'updated_at'       => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateColumn(array $row): array
    {
        return [
            'id'                => (int) $row['id'],
            'table_id'          => (int) $row['table_id'],
            'orig_header'       => (string) $row['orig_header'],
            'display_header'    => (string) $row['display_header'],
            'column_type'       => (string) $row['column_type'],
            'position'          => (int) $row['position'],
            'visible'           => (bool) $row['visible'],
            'sortable'          => (bool) $row['sortable'],
            'searchable'        => (bool) $row['searchable'],
            'filterable'        => (bool) $row['filterable'],
            'filter_type'       => (string) $row['filter_type'],
            'editable'          => (bool) $row['editable'],
            'editor_type'       => (string) $row['editor_type'],
            'width'             => $row['width'] !== null ? (string) $row['width'] : null,
            'css_class'         => $row['css_class'] !== null ? (string) $row['css_class'] : null,
            'formula'           => $row['formula'] !== null ? (string) $row['formula'] : null,
            'calc_total'        => $row['calc_total'] !== null ? (string) $row['calc_total'] : null,
            'conditional_rules' => $this->decodeJson($row['conditional_rules'] ?? null),
            'responsive_hide'   => $this->decodeJson($row['responsive_hide'] ?? null),
            'settings'          => $this->decodeJson($row['settings'] ?? null),
        ];
    }

    private function encodeJson(mixed $value): string
    {
        $encoded = wp_json_encode($value);
        return $encoded === false ? '{}' : $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
