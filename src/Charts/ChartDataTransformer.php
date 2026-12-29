<?php
/**
 * Transformador de filas tabulares a series normalizadas para gráficos,
 * con soporte de agrupación de datos (SUM, AVG, COUNT, MIN, MAX).
 *
 * @package TablasWP\Charts
 */

declare(strict_types=1);

namespace TablasWP\Charts;

if (!defined('ABSPATH')) {
    exit;
}

final class ChartDataTransformer
{
    /**
     * Convierte filas de una tabla en etiquetas y series numéricas listas para cualquier motor.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed>             $chart
     * @return array{
     *     labels: string[],
     *     series: array<int, array{name: string, key: string, color: string, data: float[]}>
     * }
     */
    public function transform(array $rows, array $chart): array
    {
        $series_cfg  = is_array($chart['series_config'] ?? null) ? $chart['series_config'] : [];
        $label_col   = sanitize_text_field((string) ($series_cfg['label_column'] ?? ''));
        $value_cols  = is_array($series_cfg['value_columns'] ?? null) ? $series_cfg['value_columns'] : [];
        $group_data  = !empty($chart['group_data']);
        $aggregation = strtoupper(sanitize_key((string) ($series_cfg['aggregation'] ?? 'SUM')));

        if ($label_col === '' && $rows !== []) {
            $first_keys = array_values(array_filter(array_keys($rows[0]), static fn($k): bool => !str_starts_with((string) $k, '_')));
            $label_col  = (string) ($first_keys[0] ?? '');
        }

        if ($value_cols === [] && $rows !== []) {
            foreach ($rows[0] as $k => $v) {
                $key = (string) $k;
                if ($key !== $label_col && !str_starts_with($key, '_') && is_numeric($v)) {
                    $value_cols[] = ['key' => $key, 'label' => $key, 'color' => ''];
                }
            }
        }

        $palette = ['#2563eb', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#06b6d4', '#ec4899'];
        $normalized_cols = [];
        foreach (array_values($value_cols) as $idx => $col) {
            if (is_string($col)) {
                $normalized_cols[] = [
                    'key'   => $col,
                    'label' => $col,
                    'color' => $palette[$idx % count($palette)],
                ];
            } elseif (is_array($col) && !empty($col['key'])) {
                $normalized_cols[] = [
                    'key'   => (string) $col['key'],
                    'label' => (string) ($col['label'] ?? $col['key']),
                    'color' => !empty($col['color']) ? (string) $col['color'] : $palette[$idx % count($palette)],
                ];
            }
        }

        if ($group_data) {
            return $this->transformGrouped($rows, $label_col, $normalized_cols, $aggregation);
        }

        $labels = [];
        $series = [];
        foreach ($normalized_cols as $col) {
            $series[$col['key']] = [
                'name'  => $col['label'],
                'key'   => $col['key'],
                'color' => $col['color'],
                'data'  => [],
            ];
        }

        foreach ($rows as $row) {
            $labels[] = wp_strip_all_tags((string) ($row[$label_col] ?? ''));
            foreach ($normalized_cols as $col) {
                $series[$col['key']]['data'][] = $this->toFloat($row[$col['key']] ?? 0);
            }
        }

        return [
            'labels' => $labels,
            'series' => array_values($series),
        ];
    }

    /**
     * Agrupa filas por la columna de categoría aplicando SUM, AVG, COUNT, MIN o MAX.
     *
     * @param array<int, array<string, mixed>>                                $rows
     * @param array<int, array{key: string, label: string, color: string}>    $cols
     * @return array{labels: string[], series: array<int, array{name: string, key: string, color: string, data: float[]}>}
     */
    private function transformGrouped(array $rows, string $label_col, array $cols, string $aggregation): array
    {
        /** @var array<string, array<string, float[]>> $buckets */
        $buckets = [];

        foreach ($rows as $row) {
            $group_key = wp_strip_all_tags((string) ($row[$label_col] ?? __('Sin categoría', 'tablaswp')));
            if (!isset($buckets[$group_key])) {
                $buckets[$group_key] = [];
            }

            foreach ($cols as $col) {
                $buckets[$group_key][$col['key']][] = $this->toFloat($row[$col['key']] ?? 0);
            }
        }

        $labels = array_keys($buckets);
        $series = [];

        foreach ($cols as $col) {
            $data_points = [];
            foreach ($labels as $lbl) {
                $vals = $buckets[$lbl][$col['key']] ?? [];
                $data_points[] = $this->aggregate($vals, $aggregation);
            }

            $series[] = [
                'name'  => $col['label'],
                'key'   => $col['key'],
                'color' => $col['color'],
                'data'  => $data_points,
            ];
        }

        return [
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * @param float[] $values
     */
    private function aggregate(array $values, string $op): float
    {
        if ($values === []) {
            return 0.0;
        }

        $val = match ($op) {
            'AVG'   => array_sum($values) / count($values),
            'COUNT' => (float) count($values),
            'MIN'   => min($values),
            'MAX'   => max($values),
            default => array_sum($values),
        };

        return round((float) $val, 4);
    }

    private function toFloat(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        $clean = preg_replace('/[^0-9\.\-]/', '', str_replace(',', '.', (string) $value));
        return is_numeric($clean) ? (float) $clean : 0.0;
    }
}
