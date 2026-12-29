<?php
/**
 * Conector de Tablas Simples (editor visual tipo hoja de cálculo respaldado por wp_tablaswp_rows).
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use TablasWP\Tables\RowRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class SimpleTableSource extends AbstractDataSource
{
    private RowRepository $rows;

    public function __construct(RowRepository $rows)
    {
        $this->rows = $rows;
    }

    public function getType(): string
    {
        return 'simple';
    }

    public function testConnection(array $config): array
    {
        return [
            'ok'      => true,
            'message' => __('Tabla simple local lista para edición.', 'tablaswp'),
        ];
    }

    public function fetch(array $config, array $context = []): array
    {
        $table = is_array($context['table'] ?? null) ? $context['table'] : [];
        if ($table === []) {
            return ['columns' => [], 'rows' => [], 'total' => 0];
        }

        $result = $this->rows->query($table, [
            'page'      => (int) ($context['page'] ?? 1),
            'per_page'  => (int) ($context['per_page'] ?? 100),
            'search'    => (string) ($context['search'] ?? ''),
            'order_dir' => (string) ($context['order_dir'] ?? 'ASC'),
        ]);

        $flat_rows = [];
        foreach ($result['rows'] as $entry) {
            $row                = is_array($entry['data'] ?? null) ? $entry['data'] : [];
            $row['_row_id']     = $entry['_row_id'];
            $row['_row_index']  = $entry['_row_index'];
            $flat_rows[]        = $row;
        }

        $columns = is_array($table['columns'] ?? null) && $table['columns'] !== []
            ? $table['columns']
            : $this->inferColumns($flat_rows);

        return [
            'columns' => $columns,
            'rows'    => $flat_rows,
            'total'   => $result['filtered'],
        ];
    }
}
