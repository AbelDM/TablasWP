<?php
/**
 * Servicio de Inteligencia Artificial de TablasWP (TablasWP AI).
 *
 * Genera borradores (sin guardar automáticamente) de:
 * - Tablas completas con columnas y estructura
 * - Consultas SQL de solo lectura basadas en el esquema de WordPress
 * - Sugerencias de gráficos para tablas existentes
 *
 * Protegido por Feature Flag `ai_assistant`, credenciales cifradas AES-256-CBC
 * y soporte para proxy remoto autenticado con cabeceras firmadas anti-nulled.
 *
 * @package TablasWP\AI
 */

declare(strict_types=1);

namespace TablasWP\AI;

use RuntimeException;
use TablasWP\Charts\ChartRepository;
use TablasWP\Security\Encryption;
use TablasWP\Security\LicenseManager;
use TablasWP\Tables\RowRepository;
use TablasWP\Tables\TableRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class AiAssistantService
{
    private Encryption $encryption;
    private LicenseManager $license;
    private TableRepository $tables;
    private RowRepository $rows;
    private ChartRepository $charts;

    public function __construct(
        Encryption $encryption,
        LicenseManager $license,
        TableRepository $tables,
        RowRepository $rows,
        ChartRepository $charts
    ) {
        $this->encryption = $encryption;
        $this->license    = $license;
        $this->tables     = $tables;
        $this->rows       = $rows;
        $this->charts     = $charts;
    }

    /**
     * Genera un borrador de tabla (título, columnas y filas sugeridas) sin persistirlo aún.
     *
     * @return array<string, mixed>
     */
    public function generateTableDraft(string $prompt): array
    {
        $this->assertAllowed();
        $prompt = sanitize_textarea_field(trim($prompt));
        if ($prompt === '') {
            throw new RuntimeException(__('Describe la tabla que deseas generar.', 'tablaswp'));
        }

        $system = 'Eres TablasWP AI. Responde ÚNICAMENTE con un objeto JSON válido con las claves: '
            . '{"title": string, "columns": [{"orig_header": string, "display_header": string, "column_type": "string|int|float|date|email|link"}], "rows": [object]}. '
            . 'No incluyas bloques markdown ni texto adicional.';

        $parsed = $this->callModelJson($system, $prompt);

        return [
            'draft_type' => 'table',
            'title'      => sanitize_text_field((string) ($parsed['title'] ?? __('Borrador IA', 'tablaswp'))),
            'columns'    => is_array($parsed['columns'] ?? null) ? $parsed['columns'] : [],
            'rows'       => is_array($parsed['rows'] ?? null) ? $parsed['rows'] : [],
        ];
    }

    /**
     * Genera un borrador de consulta SQL SELECT segura usando los nombres de tablas de WP.
     *
     * @return array<string, mixed>
     */
    public function generateSqlDraft(string $prompt): array
    {
        $this->assertAllowed();
        $prompt = sanitize_textarea_field(trim($prompt));
        if ($prompt === '') {
            throw new RuntimeException(__('Describe la consulta SQL que deseas generar.', 'tablaswp'));
        }

        global $wpdb;
        $prefix = $wpdb->prefix;
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
        $schema = is_array($tables) ? implode(', ', array_slice($tables, 0, 30)) : '';

        $system = "Eres TablasWP AI experto en MySQL para WordPress (prefijo: {$prefix}). "
            . "Tablas disponibles: {$schema}. "
            . 'Genera ÚNICAMENTE una consulta SELECT de solo lectura (nunca INSERT/UPDATE/DELETE/DROP). '
            . 'Responde SOLO con JSON válido: {"title": string, "query": string, "explanation": string}.';

        $parsed = $this->callModelJson($system, $prompt);
        $query  = rtrim(trim((string) ($parsed['query'] ?? '')), ';');

        if (preg_match('/^\s*SELECT\b/i', $query) !== 1 || str_contains($query, ';')) {
            throw new RuntimeException(__('La IA no generó una consulta SELECT segura. Intenta reformular la solicitud.', 'tablaswp'));
        }

        return [
            'draft_type'  => 'sql',
            'title'       => sanitize_text_field((string) ($parsed['title'] ?? __('Consulta SQL IA', 'tablaswp'))),
            'query'       => $query,
            'explanation' => sanitize_textarea_field((string) ($parsed['explanation'] ?? '')),
        ];
    }

    /**
     * Sugiere un borrador de gráfico óptimo para una tabla existente.
     *
     * @return array<string, mixed>
     */
    public function suggestChartDraft(int $table_id, string $prompt = ''): array
    {
        $this->assertAllowed();
        $table = $this->tables->find($table_id);
        if ($table === null) {
            throw new RuntimeException(__('Tabla no encontrada para sugerir gráfico.', 'tablaswp'));
        }

        $cols_summary = wp_json_encode($table['columns'] ?? []) ?: '[]';
        $system       = 'Eres TablasWP AI experto en visualización de datos. '
            . 'Responde ÚNICAMENTE con JSON válido: '
            . '{"title": string, "engine": "chartjs|google|highcharts|apexcharts", "chart_type": "bar|line|area|pie|doughnut", '
            . '"group_data": boolean, "series_config": {"label_column": string, "value_columns": [{"key": string, "label": string}], "aggregation": "SUM|AVG|COUNT"}, "rationale": string}.';

        $user_msg = "Tabla: {$table['title']}. Columnas: {$cols_summary}. Preferencia del usuario: " . sanitize_textarea_field($prompt);
        $parsed   = $this->callModelJson($system, $user_msg);

        return [
            'draft_type'    => 'chart',
            'table_id'      => $table_id,
            'title'         => sanitize_text_field((string) ($parsed['title'] ?? ($table['title'] . ' — Gráfico'))),
            'engine'        => sanitize_key((string) ($parsed['engine'] ?? 'chartjs')),
            'chart_type'    => sanitize_key((string) ($parsed['chart_type'] ?? 'bar')),
            'group_data'    => !empty($parsed['group_data']),
            'series_config' => is_array($parsed['series_config'] ?? null) ? $parsed['series_config'] : [],
            'rationale'     => sanitize_textarea_field((string) ($parsed['rationale'] ?? '')),
        ];
    }

    /**
     * Guarda en base de datos un borrador previamente revisado y aprobado por el usuario.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public function commitDraft(array $draft): array
    {
        $this->assertAllowed();
        $type = sanitize_key((string) ($draft['draft_type'] ?? ''));

        if ($type === 'table') {
            $table_id = $this->tables->create([
                'title'      => (string) ($draft['title'] ?? __('Tabla IA', 'tablaswp')),
                'table_type' => 'simple',
                'editable'   => true,
                'columns'    => is_array($draft['columns'] ?? null) ? $draft['columns'] : [],
            ]);
            if ($table_id <= 0) {
                throw new RuntimeException(__('No se pudo guardar el borrador de tabla.', 'tablaswp'));
            }
            if (!empty($draft['rows']) && is_array($draft['rows'])) {
                $this->rows->replaceAll($table_id, $draft['rows']);
            }
            return ['saved' => true, 'type' => 'table', 'id' => $table_id];
        }

        if ($type === 'sql') {
            $table_id = $this->tables->create([
                'title'         => (string) ($draft['title'] ?? __('Tabla SQL IA', 'tablaswp')),
                'table_type'    => 'sql',
                'source_config' => ['query' => (string) ($draft['query'] ?? '')],
            ]);
            if ($table_id <= 0) {
                throw new RuntimeException(__('No se pudo guardar el borrador SQL.', 'tablaswp'));
            }
            return ['saved' => true, 'type' => 'sql', 'id' => $table_id];
        }

        if ($type === 'chart') {
            $chart_id = $this->charts->create([
                'table_id'      => (int) ($draft['table_id'] ?? 0),
                'title'         => (string) ($draft['title'] ?? __('Gráfico IA', 'tablaswp')),
                'engine'        => (string) ($draft['engine'] ?? 'chartjs'),
                'chart_type'    => (string) ($draft['chart_type'] ?? 'bar'),
                'group_data'    => !empty($draft['group_data']),
                'series_config' => is_array($draft['series_config'] ?? null) ? $draft['series_config'] : [],
            ]);
            if ($chart_id <= 0) {
                throw new RuntimeException(__('No se pudo guardar el borrador de gráfico.', 'tablaswp'));
            }
            return ['saved' => true, 'type' => 'chart', 'id' => $chart_id];
        }

        throw new RuntimeException(__('Tipo de borrador no soportado.', 'tablaswp'));
    }

    private function assertAllowed(): void
    {
        if (!$this->license->hasFeature('ai_assistant')) {
            throw new RuntimeException(__('TablasWP AI requiere una licencia activa con el módulo AI Assistant.', 'tablaswp'));
        }
    }

    /**
     * Invoca el proveedor de IA (proxy remoto con licencia o Gemini/OpenAI con API key cifrada).
     *
     * @return array<string, mixed>
     */
    private function callModelJson(string $system_prompt, string $user_prompt): array
    {
        // 1. Si hay un proxy remoto propietario configurado, autenticar con cabeceras firmadas anti-nulled.
        $proxy_url = apply_filters('tablaswp_ai_proxy_url', '');
        if (is_string($proxy_url) && $proxy_url !== '') {
            $response = wp_safe_remote_post(esc_url_raw($proxy_url), [
                'timeout'   => 30,
                'sslverify' => true,
                'headers'   => array_merge(
                    ['Content-Type' => 'application/json'],
                    $this->license->getRemoteProxyHeaders()
                ),
                'body'      => wp_json_encode(['system' => $system_prompt, 'prompt' => $user_prompt]) ?: '{}',
            ]);

            return $this->extractJsonFromHttpResponse($response, 'proxy');
        }

        // 2. Proveedor directo (Gemini / OpenAI) usando la API Key cifrada en wp_options.
        $creds   = get_option('tablaswp_credentials', []);
        $api_key = (is_array($creds) && !empty($creds['ai_api_key']) && is_string($creds['ai_api_key']))
            ? $this->encryption->decrypt($creds['ai_api_key'])
            : '';

        if ($api_key === '') {
            throw new RuntimeException(__('Configura tu API Key de IA (Gemini u OpenAI) en TablasWP > Configuración.', 'tablaswp'));
        }

        $settings = get_option('tablaswp_settings', []);
        $provider = is_array($settings) ? sanitize_key((string) ($settings['ai_provider'] ?? 'gemini')) : 'gemini';

        if ($provider === 'openai') {
            $response = wp_safe_remote_post('https://api.openai.com/v1/chat/completions', [
                'timeout'   => 30,
                'sslverify' => true,
                'headers'   => [
                    'Authorization' => 'Bearer ' . $api_key,
                    'Content-Type'  => 'application/json',
                ],
                'body'      => wp_json_encode([
                    'model'           => 'gpt-4o-mini',
                    'response_format' => ['type' => 'json_object'],
                    'messages'        => [
                        ['role' => 'system', 'content' => $system_prompt],
                        ['role' => 'user', 'content' => $user_prompt],
                    ],
                ]) ?: '{}',
            ]);

            return $this->extractJsonFromHttpResponse($response, 'openai');
        }

        // Default: Google Gemini API
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent';
        $response = wp_safe_remote_post($endpoint, [
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'   => 'application/json',
                'x-goog-api-key' => $api_key,
            ],
            'body'      => wp_json_encode([
                'systemInstruction' => ['parts' => [['text' => $system_prompt]]],
                'contents'          => [['role' => 'user', 'parts' => [['text' => $user_prompt]]]],
                'generationConfig'  => ['responseMimeType' => 'application/json'],
            ]) ?: '{}',
        ]);

        return $this->extractJsonFromHttpResponse($response, 'gemini');
    }

    /**
     * @param array<string, mixed>|\WP_Error $response
     * @return array<string, mixed>
     */
    private function extractJsonFromHttpResponse(array|\WP_Error $response, string $provider): array
    {
        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300 || !is_array($body)) {
            throw new RuntimeException(sprintf(__('El servicio de IA devolvió un error (HTTP %d).', 'tablaswp'), $code));
        }

        $text = match ($provider) {
            'openai' => (string) ($body['choices'][0]['message']['content'] ?? ''),
            'gemini' => (string) ($body['candidates'][0]['content']['parts'][0]['text'] ?? ''),
            default  => isset($body['result']) ? (is_string($body['result']) ? $body['result'] : (string) wp_json_encode($body['result'])) : (string) wp_json_encode($body),
        };

        $text   = trim(preg_replace('/^```(?:json)?|```$/m', '', $text) ?? $text);
        $parsed = json_decode($text, true);

        if (!is_array($parsed)) {
            throw new RuntimeException(__('La respuesta de la IA no pudo interpretarse como JSON válido.', 'tablaswp'));
        }

        return $parsed;
    }
}
