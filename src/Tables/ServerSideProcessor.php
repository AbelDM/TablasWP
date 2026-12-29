<?php
/**
 * Motor de Procesamiento Server-Side (AJAX / REST) para tablas a gran escala.
 *
 * Soporta búsqueda global, filtros por columna (texto, rango numérico, rango de fechas,
 * selección), ordenamiento, paginación, RBAC, evaluación de fórmulas, formato
 * condicional y cálculo de totales agregados.
 *
 * @package TablasWP\Tables
 */

declare(strict_types=1);

namespace TablasWP\Tables;

use TablasWP\DataSources\DataSourceFactory;
use TablasWP\Security\LicenseManager;

if (!defined('ABSPATH')) {
    exit;
}

final class ServerSideProcessor
{
    private DataSourceFactory $sources;
    private RowRepository $rows;
    private FormulaEngine $formulas;
    private CacheManager $cache;
    private LicenseManager $license;

    public function __construct(
        DataSourceFactory $sources,
        RowRepository $rows,
        FormulaEngine $formulas,
        CacheManager $cache,
        LicenseManager $license
    ) {
        $this->sources  = $sources;
        $this->rows     = $rows;
        $this->formulas = $formulas;
        $this->cache    = $cache;
        $this->license  = $license;
    }

    /**
     * Procesa una petición Server-Side sobre una tabla hidratada.
     *
     * @param array<string, mixed> $table
     * @param array<string, mixed> $request_params
     * @return array{
     *     draw: int,
     *     recordsTotal: int,
     *     recordsFiltered: int,
     *     columns: array<int, array<string, mixed>>,
     *     data: array<int, array<string, mixed>>,
     *     formatting: array<int, array<string, mixed>>,
     *     totals: array<string, array{operation: string, value: float}>
     * }
     */
    public function process(array $table, array $request_params): array
    {
        $draw       = max(1, (int) ($request_params['draw'] ?? 1));
        $page       = max(1, (int) ($request_params['page'] ?? 1));
        $per_page   = min(500, max(1, (int) ($request_params['per_page'] ?? 25)));
        $search     = sanitize_text_field((string) ($request_params['search'] ?? ''));
        $sort_col   = sanitize_text_field((string) ($request_params['sort_col'] ?? ''));
        $sort_dir   = strtoupper((string) ($request_params['sort_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
        $filters    = is_array($request_params['filters'] ?? null) ? $request_params['filters'] : [];
        $table_id   = (int) ($table['id'] ?? 0);
        $table_type = (string) ($table['table_type'] ?? 'simple');

        // 1. Vía rápida nativa SQL para tablas simples con Server-Side activo (escala a millones de filas).
        if ($table_type === 'simple' && !empty($table['server_side']) && $this->license->hasFeature('server_side') && $filters === []) {
            $db_result = $this->rows->query($table, [
                'page'      => $page,
                'per_page'  => $per_page,
                'search'    => $search,
                'order_dir' => $sort_dir,
            ]);

            $page_rows = [];
            foreach ($db_result['rows'] as $entry) {
                $r               = is_array($entry['data'] ?? null) ? $entry['data'] : [];
                $r['_row_id']    = $entry['_row_id'];
                $r['_row_index'] = $entry['_row_index'];
                $page_rows[]     = $r;
            }

            $columns = is_array($table['columns'] ?? null) ? $table['columns'] : [];
            return $this->finalizePayload($draw, $db_result['total'], $db_result['filtered'], $columns, $page_rows);
        }

        // 2. Obtención desde conector (con soporte de caché por tabla).
        $raw_dataset = $this->loadDataset($table);
        $columns     = !empty($table['columns']) && is_array($table['columns'])
            ? $table['columns']
            : ($raw_dataset['columns'] ?? []);
        $all_rows    = is_array($raw_dataset['rows'] ?? null) ? $raw_dataset['rows'] : [];
        $total       = count($all_rows);

        // Evaluar fórmulas antes de filtrar/ordenar para que las columnas calculadas sean filtrables.
        $all_rows = $this->applyFormulas($columns, $all_rows);

        // 3. Filtrado global y por columna.
        $filtered_rows = $this->applyFilters($all_rows, $columns, $search, $filters);
        $filtered      = count($filtered_rows);

        // 4. Ordenamiento.
        if ($sort_col !== '') {
            usort($filtered_rows, static function (array $a, array $b) use ($sort_col, $sort_dir): int {
                $va = $a[$sort_col] ?? '';
                $vb = $b[$sort_col] ?? '';

                if (is_numeric($va) && is_numeric($vb)) {
                    $cmp = ((float) $va) <=> ((float) $vb);
                } else {
                    $cmp = strnatcasecmp((string) $va, (string) $vb);
                }

                return $sort_dir === 'DESC' ? -$cmp : $cmp;
            });
        }

        // 5. Paginación.
        $offset    = ($page - 1) * $per_page;
        $page_rows = array_slice($filtered_rows, $offset, $per_page);

        // Totales calculados sobre el conjunto filtrado completo (comportamiento empresarial tipo wpDataTables).
        $totals = $this->formulas->calculateTotals($columns, $filtered_rows);

        return $this->finalizePayload($draw, $total, $filtered, $columns, $page_rows, $totals);
    }

    /**
     * @param array<string, mixed> $table
     * @return array{columns: array<int, array<string, mixed>>, rows: array<int, array<string, mixed>>, total: int}
     */
    private function loadDataset(array $table): array
    {
        $table_id = (int) ($table['id'] ?? 0);
        $ttl      = (int) ($table['cache_ttl'] ?? 0);

        if ($ttl > 0 && empty($table['user_only_rows'])) {
            $cached = $this->cache->get($table_id, 'rows');
            if ($cached !== null) {
                return $cached;
            }
        }

        $connector = $this->sources->make((string) ($table['table_type'] ?? 'simple'));
        $dataset   = $connector->fetch(
            is_array($table['source_config'] ?? null) ? $table['source_config'] : [],
            ['table' => $table, 'page' => 1, 'per_page' => 5000]
        );

        if ($ttl > 0 && empty($table['user_only_rows'])) {
            $this->cache->set($table_id, $dataset, $ttl, 'rows');
        }

        return $dataset;
    }

    /**
     * @param array<int, array<string, mixed>> $columns
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function applyFormulas(array $columns, array $rows): array
    {
        $formula_cols = array_filter(
            $columns,
            static fn(array $c): bool => ($c['column_type'] ?? '') === 'formula' && !empty($c['formula'])
        );

        if ($formula_cols === []) {
            return $rows;
        }

        foreach ($rows as &$row) {
            foreach ($formula_cols as $col) {
                $key       = (string) $col['orig_header'];
                $row[$key] = $this->formulas->evaluateRowFormula((string) $col['formula'], $row);
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $columns
     * @param array<string, mixed>             $filters
     * @return array<int, array<string, mixed>>
     */
    private function applyFilters(array $rows, array $columns, string $search, array $filters): array
    {
        if ($search === '' && $filters === []) {
            return $rows;
        }

        $search_lower = mb_strtolower($search);

        return array_values(array_filter($rows, static function (array $row) use ($search_lower, $filters): bool {
            if ($search_lower !== '') {
                $matched = false;
                foreach ($row as $k => $v) {
                    if (str_starts_with((string) $k, '_')) {
                        continue;
                    }
                    if (str_contains(mb_strtolower(wp_strip_all_tags((string) $v)), $search_lower)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return false;
                }
            }

            foreach ($filters as $col_key => $filter_val) {
                if ($filter_val === '' || $filter_val === null) {
                    continue;
                }

                $cell = $row[$col_key] ?? '';

                // Filtro de rango numérico o de fechas: ['min' => ..., 'max' => ...]
                if (is_array($filter_val)) {
                    if (isset($filter_val['min']) && $filter_val['min'] !== '') {
                        if (is_numeric($filter_val['min']) && is_numeric($cell)) {
                            if ((float) $cell < (float) $filter_val['min']) {
                                return false;
                            }
                        } elseif ((string) $cell < (string) $filter_val['min']) {
                            return false;
                        }
                    }
                    if (isset($filter_val['max']) && $filter_val['max'] !== '') {
                        if (is_numeric($filter_val['max']) && is_numeric($cell)) {
                            if ((float) $cell > (float) $filter_val['max']) {
                                return false;
                            }
                        } elseif ((string) $cell > (string) $filter_val['max']) {
                            return false;
                        }
                    }
                    if (isset($filter_val['in']) && is_array($filter_val['in']) && $filter_val['in'] !== []) {
                        if (!in_array((string) $cell, array_map('strval', $filter_val['in']), true)) {
                            return false;
                        }
                    }
                    continue;
                }

                if (!str_contains(mb_strtolower(wp_strip_all_tags((string) $cell)), mb_strtolower((string) $filter_val))) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Aplica formato condicional y empaqueta la respuesta JSON final.
     *
     * @param array<int, array<string, mixed>>                        $columns
     * @param array<int, array<string, mixed>>                        $page_rows
     * @param array<string, array{operation: string, value: float}>|null $totals
     * @return array<string, mixed>
     */
    private function finalizePayload(
        int $draw,
        int $total,
        int $filtered,
        array $columns,
        array $page_rows,
        ?array $totals = null
    ): array {
        $page_rows = $this->applyFormulas($columns, $page_rows);
        $formatting = [];

        foreach ($page_rows as $idx => $row) {
            $row_fmt = ['row_class' => '', 'cells' => []];
            foreach ($columns as $col) {
                $rules = is_array($col['conditional_rules'] ?? null) ? $col['conditional_rules'] : [];
                if ($rules === []) {
                    continue;
                }
                $key = (string) $col['orig_header'];
                $res = $this->formulas->evaluateConditionalRules($row[$key] ?? '', $rules);
                if ($res['row_class'] !== '') {
                    $row_fmt['row_class'] = trim($row_fmt['row_class'] . ' ' . $res['row_class']);
                }
                if ($res['css_class'] !== '' || $res['cell_style'] !== []) {
                    $row_fmt['cells'][$key] = [
                        'css_class' => $res['css_class'],
                        'style'     => $res['cell_style'],
                    ];
                }
            }
            if ($row_fmt['row_class'] !== '' || $row_fmt['cells'] !== []) {
                $formatting[$idx] = $row_fmt;
            }
        }

        return [
            'draw'            => $draw,
            'recordsTotal'    => $total,
            'recordsFiltered' => $filtered,
            'columns'         => $columns,
            'data'            => $page_rows,
            'formatting'      => $formatting,
            'totals'          => $totals ?? $this->formulas->calculateTotals($columns, $page_rows),
        ];
    }
}
