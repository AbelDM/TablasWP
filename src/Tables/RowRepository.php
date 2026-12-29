<?php
/**
 * Repositorio CRUD de filas (wp_tablaswp_rows) con control RBAC por usuario/rol
 * y soporte para búsqueda, filtrado y paginación a gran escala.
 *
 * @package TablasWP\Tables
 */

declare(strict_types=1);

namespace TablasWP\Tables;

if (!defined('ABSPATH')) {
    exit;
}

final class RowRepository
{
    private \wpdb $wpdb;
    private string $rows_table;

    public function __construct(?\wpdb $wpdb = null)
    {
        global $wpdb;
        $this->wpdb       = $wpdb;
        $this->rows_table = $this->wpdb->prefix . 'tablaswp_rows';
    }

    /**
     * Consulta filas de una tabla con filtros, búsqueda, paginación y RBAC (owner_user_id).
     *
     * @param array<string, mixed> $table  Configuración hidratada de la tabla.
     * @param array<string, mixed> $query  Parámetros: page, per_page, search, order_dir.
     * @return array{rows: array<int, array<string, mixed>>, total: int, filtered: int}
     */
    public function query(array $table, array $query = []): array
    {
        $table_id = (int) ($table['id'] ?? 0);
        if ($table_id <= 0) {
            return ['rows' => [], 'total' => 0, 'filtered' => 0];
        }

        $page      = max(1, (int) ($query['page'] ?? 1));
        $per_page  = min(500, max(1, (int) ($query['per_page'] ?? 25)));
        $offset    = ($page - 1) * $per_page;
        $search    = isset($query['search']) ? sanitize_text_field((string) $query['search']) : '';
        $order_dir = strtoupper((string) ($query['order_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

        $base_where  = ['table_id = %d'];
        $base_params = [$table_id];

        // RBAC: Si la tabla restringe filas por usuario y no es administrador, filtrar por owner_user_id.
        if (!empty($table['user_only_rows']) && !current_user_can('manage_options')) {
            $current_user_id = get_current_user_id();
            if ($current_user_id <= 0) {
                return ['rows' => [], 'total' => 0, 'filtered' => 0];
            }
            $base_where[]  = 'owner_user_id = %d';
            $base_params[] = $current_user_id;
        }

        $base_sql = implode(' AND ', $base_where);
        $total    = (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COUNT(*) FROM {$this->rows_table} WHERE {$base_sql}", ...$base_params)
        );

        $filter_where  = $base_where;
        $filter_params = $base_params;

        if ($search !== '') {
            $filter_where[]  = 'search_text LIKE %s';
            $filter_params[] = '%' . $this->wpdb->esc_like($search) . '%';
        }

        $filter_sql = implode(' AND ', $filter_where);
        $filtered   = $search !== ''
            ? (int) $this->wpdb->get_var(
                $this->wpdb->prepare("SELECT COUNT(*) FROM {$this->rows_table} WHERE {$filter_sql}", ...$filter_params)
            )
            : $total;

        $sql = "SELECT id, table_id, row_index, row_data, owner_user_id, created_at, updated_at
                FROM {$this->rows_table}
                WHERE {$filter_sql}
                ORDER BY row_index {$order_dir}, id {$order_dir}
                LIMIT %d OFFSET %d";

        $results = $this->wpdb->get_results(
            $this->wpdb->prepare($sql, ...array_merge($filter_params, [$per_page, $offset])),
            ARRAY_A
        );

        $rows = [];
        if (is_array($results)) {
            foreach ($results as $r) {
                $decoded = json_decode((string) $r['row_data'], true);
                $rows[]  = [
                    '_row_id'       => (int) $r['id'],
                    '_row_index'    => (int) $r['row_index'],
                    '_owner_user_id' => (int) $r['owner_user_id'],
                    'data'          => is_array($decoded) ? $decoded : [],
                    'created_at'    => (string) $r['created_at'],
                    'updated_at'    => (string) $r['updated_at'],
                ];
            }
        }

        return [
            'rows'     => $rows,
            'total'    => $total,
            'filtered' => $filtered,
        ];
    }

    /**
     * Inserta una fila individual respetando el usuario propietario (RBAC).
     *
     * @param array<string, mixed> $row_data
     */
    public function insert(int $table_id, array $row_data, ?int $row_index = null, ?int $owner_user_id = null): int
    {
        $sanitized = $this->sanitizeRowData($row_data);
        $user_id   = get_current_user_id();
        $owner     = $owner_user_id ?? $user_id;

        if ($row_index === null) {
            // Desplazar filas existentes para que la nueva fila aparezca primero (row_index = 1).
            $this->wpdb->query(
                $this->wpdb->prepare(
                    "UPDATE {$this->rows_table} SET row_index = row_index + 1 WHERE table_id = %d",
                    $table_id
                )
            );
            $row_index = 1;
        }

        $json = wp_json_encode($sanitized);
        if ($json === false) {
            return 0;
        }

        $inserted = $this->wpdb->insert(
            $this->rows_table,
            [
                'table_id'      => $table_id,
                'row_index'     => $row_index,
                'row_data'      => $json,
                'search_text'   => $this->buildSearchText($sanitized),
                'owner_user_id' => $owner,
                'created_by'    => $user_id,
                'updated_by'    => $user_id,
            ],
            ['%d', '%d', '%s', '%s', '%d', '%d', '%d']
        );

        return $inserted !== false ? (int) $this->wpdb->insert_id : 0;
    }

    /**
     * Actualiza una fila verificando propiedad RBAC si user_only_rows está activo.
     *
     * @param array<string, mixed> $table
     * @param array<string, mixed> $row_data
     */
    public function update(array $table, int $row_id, array $row_data): bool
    {
        $table_id = (int) ($table['id'] ?? 0);
        if ($table_id <= 0 || $row_id <= 0) {
            return false;
        }

        if (!$this->canUserModifyRow($table, $row_id)) {
            return false;
        }

        $sanitized = $this->sanitizeRowData($row_data);
        $json      = wp_json_encode($sanitized);
        if ($json === false) {
            return false;
        }

        $updated = $this->wpdb->update(
            $this->rows_table,
            [
                'row_data'    => $json,
                'search_text' => $this->buildSearchText($sanitized),
                'updated_by'  => get_current_user_id(),
            ],
            [
                'id'       => $row_id,
                'table_id' => $table_id,
            ],
            ['%s', '%s', '%d'],
            ['%d', '%d']
        );

        return $updated !== false;
    }

    /**
     * Elimina una fila verificando permisos RBAC.
     *
     * @param array<string, mixed> $table
     */
    public function delete(array $table, int $row_id): bool
    {
        $table_id = (int) ($table['id'] ?? 0);
        if ($table_id <= 0 || $row_id <= 0) {
            return false;
        }

        if (!$this->canUserModifyRow($table, $row_id)) {
            return false;
        }

        $deleted = $this->wpdb->delete(
            $this->rows_table,
            [
                'id'       => $row_id,
                'table_id' => $table_id,
            ],
            ['%d', '%d']
        );

        return $deleted !== false && $deleted > 0;
    }

    /**
     * Reemplaza masivamente las filas de una tabla (útil para sincronizaciones de fuentes externas).
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function replaceAll(int $table_id, array $rows): int
    {
        $this->wpdb->delete($this->rows_table, ['table_id' => $table_id], ['%d']);

        $count = 0;
        foreach (array_values($rows) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($this->insert($table_id, $row, $index + 1) > 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Evalúa si el usuario actual puede ver/editar la tabla según roles permitidos.
     *
     * @param array<string, mixed> $table
     */
    public function canUserAccessTable(array $table): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }

        $allowed_roles = is_array($table['allowed_roles'] ?? null) ? $table['allowed_roles'] : [];
        if ($allowed_roles === []) {
            return true;
        }

        $user = wp_get_current_user();
        if ($user->ID === 0) {
            return in_array('guest', $allowed_roles, true);
        }

        return array_intersect($user->roles, $allowed_roles) !== [];
    }

    /**
     * Evalúa si el usuario actual tiene permiso para modificar/eliminar una fila específica.
     *
     * @param array<string, mixed> $table
     */
    private function canUserModifyRow(array $table, int $row_id): bool
    {
        if (current_user_can('manage_options') || current_user_can('tablaswp_edit_tables')) {
            return true;
        }

        if (empty($table['editable']) || !current_user_can('tablaswp_edit_rows')) {
            return false;
        }

        if (!$this->canUserAccessTable($table)) {
            return false;
        }

        if (empty($table['user_only_rows'])) {
            return true;
        }

        $owner_id = (int) $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT owner_user_id FROM {$this->rows_table} WHERE id = %d AND table_id = %d LIMIT 1",
                $row_id,
                (int) $table['id']
            )
        );

        return $owner_id > 0 && $owner_id === get_current_user_id();
    }

    /**
     * Sanitiza claves y valores de una fila preservando HTML seguro en campos ricos.
     *
     * @param array<string, mixed> $row_data
     * @return array<string, mixed>
     */
    private function sanitizeRowData(array $row_data): array
    {
        $clean = [];
        foreach ($row_data as $key => $value) {
            $safe_key = sanitize_text_field((string) $key);
            if ($safe_key === '') {
                continue;
            }

            if (is_array($value)) {
                $clean[$safe_key] = array_map(static fn($v) => sanitize_text_field((string) $v), $value);
            } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $clean[$safe_key] = $value;
            } else {
                $clean[$safe_key] = wp_kses_post((string) $value);
            }
        }

        return $clean;
    }

    /**
     * Construye texto plano denormalizado para acelerar búsquedas Server-Side.
     *
     * @param array<string, mixed> $row_data
     */
    private function buildSearchText(array $row_data): string
    {
        $parts = [];
        foreach ($row_data as $val) {
            if (is_array($val)) {
                $parts[] = implode(' ', array_map('strval', $val));
            } elseif (is_scalar($val)) {
                $parts[] = wp_strip_all_tags((string) $val);
            }
        }

        return mb_substr(trim(implode(' ', $parts)), 0, 65000);
    }
}
