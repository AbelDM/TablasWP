<?php
/**
 * Repositorio CRUD para gráficos (wp_tablaswp_charts).
 *
 * @package TablasWP\Charts
 */

declare(strict_types=1);

namespace TablasWP\Charts;

if (!defined('ABSPATH')) {
    exit;
}

final class ChartRepository
{
    public const SUPPORTED_ENGINES = [
        'chartjs',
        'google',
        'highcharts',
        'apexcharts',
    ];

    private \wpdb $wpdb;
    private string $charts_table;

    public function __construct(?\wpdb $wpdb = null)
    {
        global $wpdb;
        $this->wpdb         = $wpdb;
        $this->charts_table = $this->wpdb->prefix . 'tablaswp_charts';
    }

    /**
     * Lista gráficos opcionalmente filtrados por tabla padre.
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(?int $table_id = null): array
    {
        if ($table_id !== null && $table_id > 0) {
            $rows = $this->wpdb->get_results(
                $this->wpdb->prepare(
                    "SELECT * FROM {$this->charts_table} WHERE table_id = %d ORDER BY id DESC",
                    $table_id
                ),
                ARRAY_A
            );
        } else {
            $rows = $this->wpdb->get_results(
                "SELECT * FROM {$this->charts_table} ORDER BY id DESC LIMIT 200",
                ARRAY_A
            );
        }

        return is_array($rows) ? array_map([$this, 'hydrate'], $rows) : [];
    }

    /**
     * Obtiene un gráfico por ID.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $row = $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM {$this->charts_table} WHERE id = %d LIMIT 1", $id),
            ARRAY_A
        );

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * Crea un nuevo gráfico vinculado a una tabla.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $engine = sanitize_key((string) ($data['engine'] ?? 'chartjs'));
        if (!in_array($engine, self::SUPPORTED_ENGINES, true)) {
            $engine = 'chartjs';
        }

        $inserted = $this->wpdb->insert(
            $this->charts_table,
            [
                'uuid'             => wp_generate_uuid4(),
                'table_id'         => max(1, (int) ($data['table_id'] ?? 0)),
                'title'            => sanitize_text_field((string) ($data['title'] ?? __('Gráfico sin título', 'tablaswp'))),
                'engine'           => $engine,
                'chart_type'       => sanitize_key((string) ($data['chart_type'] ?? 'bar')),
                'follow_filtering' => isset($data['follow_filtering']) ? (!empty($data['follow_filtering']) ? 1 : 0) : 1,
                'group_data'       => !empty($data['group_data']) ? 1 : 0,
                'series_config'    => wp_json_encode($data['series_config'] ?? []) ?: '{}',
                'options'          => wp_json_encode($data['options'] ?? []) ?: '{}',
                'created_by'       => get_current_user_id(),
            ],
            ['%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d']
        );

        return $inserted !== false ? (int) $this->wpdb->insert_id : 0;
    }

    /**
     * Actualiza un gráfico existente.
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

        if (isset($data['title'])) {
            $update['title'] = sanitize_text_field((string) $data['title']);
            $formats[]       = '%s';
        }
        if (isset($data['engine'])) {
            $engine = sanitize_key((string) $data['engine']);
            if (in_array($engine, self::SUPPORTED_ENGINES, true)) {
                $update['engine'] = $engine;
                $formats[]        = '%s';
            }
        }
        if (isset($data['chart_type'])) {
            $update['chart_type'] = sanitize_key((string) $data['chart_type']);
            $formats[]            = '%s';
        }
        if (array_key_exists('follow_filtering', $data)) {
            $update['follow_filtering'] = !empty($data['follow_filtering']) ? 1 : 0;
            $formats[]                  = '%d';
        }
        if (array_key_exists('group_data', $data)) {
            $update['group_data'] = !empty($data['group_data']) ? 1 : 0;
            $formats[]            = '%d';
        }
        if (array_key_exists('series_config', $data)) {
            $update['series_config'] = wp_json_encode($data['series_config']) ?: '{}';
            $formats[]               = '%s';
        }
        if (array_key_exists('options', $data)) {
            $update['options'] = wp_json_encode($data['options']) ?: '{}';
            $formats[]         = '%s';
        }

        if ($update === []) {
            return true;
        }

        return $this->wpdb->update($this->charts_table, $update, ['id' => $id], $formats, ['%d']) !== false;
    }

    public function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $deleted = $this->wpdb->delete($this->charts_table, ['id' => $id], ['%d']);
        return $deleted !== false && $deleted > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $series  = json_decode((string) ($row['series_config'] ?? ''), true);
        $options = json_decode((string) ($row['options'] ?? ''), true);

        return [
            'id'               => (int) $row['id'],
            'uuid'             => (string) $row['uuid'],
            'table_id'         => (int) $row['table_id'],
            'title'            => (string) $row['title'],
            'engine'           => (string) $row['engine'],
            'chart_type'       => (string) $row['chart_type'],
            'follow_filtering' => (bool) $row['follow_filtering'],
            'group_data'       => (bool) $row['group_data'],
            'series_config'    => is_array($series) ? $series : [],
            'options'          => is_array($options) ? $options : [],
            'created_by'       => (int) $row['created_by'],
            'created_at'       => (string) $row['created_at'],
            'updated_at'       => (string) $row['updated_at'],
        ];
    }
}
