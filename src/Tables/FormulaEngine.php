<?php
/**
 * Motor seguro de Fórmulas matemáticas, Totales de columna (SUM, AVG, MIN, MAX)
 * y evaluación de Formato Condicional (sin usar eval()).
 *
 * @package TablasWP\Tables
 */

declare(strict_types=1);

namespace TablasWP\Tables;

if (!defined('ABSPATH')) {
    exit;
}

final class FormulaEngine
{
    /**
     * Evalúa una fórmula matemática de fila con referencias a columnas tipo {precio} * {cantidad}.
     * Utiliza un parser Shunting-Yard + RPN estrictamente aritmético (nunca eval()).
     *
     * @param string               $formula
     * @param array<string, mixed> $row
     */
    public function evaluateRowFormula(string $formula, array $row): float
    {
        $expr = preg_replace_callback(
            '/\{([a-zA-Z0-9_\-\s]+)\}/',
            static function (array $matches) use ($row): string {
                $key = trim($matches[1]);
                $val = $row[$key] ?? 0;
                $num = is_numeric($val) ? (float) $val : (float) str_replace([',', ' '], ['.', ''], (string) $val);
                return (string) $num;
            },
            $formula
        );

        if (!is_string($expr) || trim($expr) === '') {
            return 0.0;
        }

        // Permitir exclusivamente dígitos, punto decimal, espacios, paréntesis y operadores + - * /.
        if (preg_match('/^[0-9\.\+\-\*\/\(\)\s]+$/', $expr) !== 1) {
            return 0.0;
        }

        return $this->evaluateArithmetic($expr);
    }

    /**
     * Calcula totales agregados (SUM, AVG, MIN, MAX) para columnas configuradas con calc_total.
     *
     * @param array<int, array<string, mixed>> $columns
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array{operation: string, value: float}>
     */
    public function calculateTotals(array $columns, array $rows): array
    {
        $totals = [];

        foreach ($columns as $col) {
            $op = strtoupper(trim((string) ($col['calc_total'] ?? '')));
            if (!in_array($op, ['SUM', 'AVG', 'MIN', 'MAX'], true)) {
                continue;
            }

            $key    = (string) ($col['orig_header'] ?? '');
            $values = [];

            foreach ($rows as $row) {
                if (!isset($row[$key]) || $row[$key] === '' || $row[$key] === null) {
                    continue;
                }
                $raw = is_numeric($row[$key])
                    ? (float) $row[$key]
                    : (float) preg_replace('/[^0-9\.\-]/', '', str_replace(',', '.', (string) $row[$key]));
                $values[] = $raw;
            }

            if ($values === []) {
                $totals[$key] = ['operation' => $op, 'value' => 0.0];
                continue;
            }

            $result = match ($op) {
                'SUM' => array_sum($values),
                'AVG' => array_sum($values) / count($values),
                'MIN' => min($values),
                'MAX' => max($values),
            };

            $totals[$key] = [
                'operation' => $op,
                'value'     => round((float) $result, 4),
            ];
        }

        return $totals;
    }

    /**
     * Evalúa reglas de formato condicional sobre una celda y devuelve clases/estilos CSS seguros.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array{css_class: string, cell_style: array<string, string>, row_class: string}
     */
    public function evaluateConditionalRules(mixed $value, array $rules): array
    {
        $result = [
            'css_class'  => '',
            'cell_style' => [],
            'row_class'  => '',
        ];

        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            $op     = sanitize_key((string) ($rule['operator'] ?? 'eq'));
            $target = $rule['value'] ?? '';

            if (!$this->matchesCondition($value, $op, $target)) {
                continue;
            }

            if (!empty($rule['css_class'])) {
                $result['css_class'] = trim($result['css_class'] . ' ' . sanitize_html_class((string) $rule['css_class']));
            }
            if (!empty($rule['row_class'])) {
                $result['row_class'] = trim($result['row_class'] . ' ' . sanitize_html_class((string) $rule['row_class']));
            }
            if (!empty($rule['color']) && preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $rule['color']) === 1) {
                $result['cell_style']['color'] = (string) $rule['color'];
            }
            if (!empty($rule['background']) && preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $rule['background']) === 1) {
                $result['cell_style']['backgroundColor'] = (string) $rule['background'];
            }
            if (!empty($rule['font_weight']) && in_array((string) $rule['font_weight'], ['bold', '600', '700', 'normal'], true)) {
                $result['cell_style']['fontWeight'] = (string) $rule['font_weight'];
            }
        }

        return $result;
    }

    private function matchesCondition(mixed $value, string $op, mixed $target): bool
    {
        $str_val = strtolower(trim((string) $value));
        $str_tgt = strtolower(trim((string) $target));
        $num_val = is_numeric($value) ? (float) $value : null;
        $num_tgt = is_numeric($target) ? (float) $target : null;

        return match ($op) {
            'eq'       => $num_val !== null && $num_tgt !== null ? abs($num_val - $num_tgt) < 0.00001 : $str_val === $str_tgt,
            'neq'      => $num_val !== null && $num_tgt !== null ? abs($num_val - $num_tgt) >= 0.00001 : $str_val !== $str_tgt,
            'gt'       => $num_val !== null && $num_tgt !== null && $num_val > $num_tgt,
            'gte'      => $num_val !== null && $num_tgt !== null && $num_val >= $num_tgt,
            'lt'       => $num_val !== null && $num_tgt !== null && $num_val < $num_tgt,
            'lte'      => $num_val !== null && $num_tgt !== null && $num_val <= $num_tgt,
            'contains' => $str_tgt !== '' && str_contains($str_val, $str_tgt),
            'empty'    => $str_val === '',
            'not_empty' => $str_val !== '',
            default    => false,
        };
    }

    /**
     * Evaluador Shunting-Yard + RPN puro en PHP.
     */
    private function evaluateArithmetic(string $expr): float
    {
        preg_match_all('/\d+(?:\.\d+)?|[\+\-\*\/\(\)]/', $expr, $matches);
        $tokens = $matches[0] ?? [];
        if ($tokens === []) {
            return 0.0;
        }

        $output     = [];
        $ops        = [];
        $precedence = ['+' => 1, '-' => 1, '*' => 2, '/' => 2];

        $prev = null;
        foreach ($tokens as $token) {
            if (is_numeric($token)) {
                $output[] = (float) $token;
            } elseif ($token === '(') {
                $ops[] = $token;
            } elseif ($token === ')') {
                while ($ops !== [] && end($ops) !== '(') {
                    $output[] = array_pop($ops);
                }
                if ($ops !== [] && end($ops) === '(') {
                    array_pop($ops);
                }
            } elseif (isset($precedence[$token])) {
                // Soporte para signo negativo unario al inicio o tras '('.
                if ($token === '-' && ($prev === null || $prev === '(' || isset($precedence[$prev]))) {
                    $output[] = 0.0;
                }
                while (
                    $ops !== [] &&
                    end($ops) !== '(' &&
                    isset($precedence[end($ops)]) &&
                    $precedence[end($ops)] >= $precedence[$token]
                ) {
                    $output[] = array_pop($ops);
                }
                $ops[] = $token;
            }
            $prev = $token;
        }

        while ($ops !== []) {
            $op = array_pop($ops);
            if ($op !== '(') {
                $output[] = $op;
            }
        }

        $stack = [];
        foreach ($output as $item) {
            if (is_float($item)) {
                $stack[] = $item;
                continue;
            }

            $b = array_pop($stack);
            $a = array_pop($stack);
            if ($a === null || $b === null) {
                return 0.0;
            }

            $stack[] = match ($item) {
                '+' => $a + $b,
                '-' => $a - $b,
                '*' => $a * $b,
                '/' => abs($b) < 0.0000001 ? 0.0 : $a / $b,
                default => 0.0,
            };
        }

        return isset($stack[0]) ? round((float) $stack[0], 4) : 0.0;
    }
}
