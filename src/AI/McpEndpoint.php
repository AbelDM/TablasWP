<?php
/**
 * Endpoint MCP (Model Context Protocol — JSON-RPC 2.0) activable/desactivable
 * para que asistentes de IA externos consulten y operen TablasWP de forma segura.
 *
 * Protegido por:
 * - Interruptor explícito `tablaswp_settings['mcp_enabled']` (desactivado por defecto)
 * - Feature Flag `mcp_endpoint` de LicenseManager
 * - Autenticación Bearer Token verificada en tiempo constante contra `mcp_secret_token` cifrado
 *
 * @package TablasWP\AI
 */

declare(strict_types=1);

namespace TablasWP\AI;

use TablasWP\Charts\ChartRepository;
use TablasWP\Security\Encryption;
use TablasWP\Security\LicenseManager;
use TablasWP\Tables\ServerSideProcessor;
use TablasWP\Tables\TableRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

final class McpEndpoint
{
    private const PROTOCOL_VERSION = '2024-11-05';

    private Encryption $encryption;
    private LicenseManager $license;
    private TableRepository $tables;
    private ServerSideProcessor $processor;
    private ChartRepository $charts;

    public function __construct(
        Encryption $encryption,
        LicenseManager $license,
        TableRepository $tables,
        ServerSideProcessor $processor,
        ChartRepository $charts
    ) {
        $this->encryption = $encryption;
        $this->license    = $license;
        $this->tables     = $tables;
        $this->processor  = $processor;
        $this->charts     = $charts;
    }

    /**
     * Valida que MCP esté activado, licenciado y autenticado con Bearer Token cifrado.
     */
    public function checkPermission(WP_REST_Request $request): bool|WP_Error
    {
        $settings = get_option('tablaswp_settings', []);
        if (!is_array($settings) || empty($settings['mcp_enabled'])) {
            return new WP_Error('tablaswp_mcp_disabled', __('El endpoint MCP de TablasWP está desactivado.', 'tablaswp'), ['status' => 403]);
        }

        if (!$this->license->hasFeature('mcp_endpoint')) {
            return new WP_Error('tablaswp_mcp_unlicensed', __('El endpoint MCP requiere una licencia activa de TablasWP.', 'tablaswp'), ['status' => 403]);
        }

        $creds  = get_option('tablaswp_credentials', []);
        $secret = (is_array($creds) && !empty($creds['mcp_secret_token']) && is_string($creds['mcp_secret_token']))
            ? $this->encryption->decrypt($creds['mcp_secret_token'])
            : '';

        if ($secret === '') {
            return new WP_Error('tablaswp_mcp_no_token', __('Configura un Token Secreto MCP en TablasWP > Configuración.', 'tablaswp'), ['status' => 403]);
        }

        $auth = trim((string) $request->get_header('Authorization'));
        if (!str_starts_with($auth, 'Bearer ')) {
            return new WP_Error('tablaswp_mcp_unauthorized', __('Se requiere cabecera Authorization: Bearer <token>.', 'tablaswp'), ['status' => 401]);
        }

        $provided = trim(substr($auth, 7));
        if (!hash_equals($secret, $provided)) {
            return new WP_Error('tablaswp_mcp_invalid_token', __('Token MCP inválido.', 'tablaswp'), ['status' => 401]);
        }

        return true;
    }

    /**
     * Procesa peticiones JSON-RPC 2.0 del protocolo MCP.
     */
    public function handleRequest(WP_REST_Request $request): WP_REST_Response
    {
        $body   = $request->get_json_params();
        $id     = is_array($body) ? ($body['id'] ?? null) : null;
        $method = is_array($body) ? (string) ($body['method'] ?? '') : '';
        $params = is_array($body) && is_array($body['params'] ?? null) ? $body['params'] : [];

        return match ($method) {
            'initialize' => $this->jsonRpcResult($id, [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'serverInfo'      => [
                    'name'    => 'tablaswp-mcp',
                    'version' => TABLASWP_VERSION,
                ],
                'capabilities'    => [
                    'tools' => new \stdClass(),
                ],
            ]),
            'tools/list' => $this->jsonRpcResult($id, ['tools' => $this->getToolDefinitions()]),
            'tools/call' => $this->handleToolCall($id, $params),
            default      => $this->jsonRpcError($id, -32601, 'Method not found: ' . sanitize_text_field($method)),
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getToolDefinitions(): array
    {
        return [
            [
                'name'        => 'list_tables',
                'description' => 'Lista las tablas configuradas en TablasWP con su ID, título, slug y tipo.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'search' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name'        => 'get_table_schema',
                'description' => 'Obtiene la configuración y definición de columnas de una tabla por ID.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'table_id' => ['type' => 'integer'],
                    ],
                    'required'   => ['table_id'],
                ],
            ],
            [
                'name'        => 'query_table_rows',
                'description' => 'Consulta filas filtradas y totales de una tabla de TablasWP.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'table_id' => ['type' => 'integer'],
                        'search'   => ['type' => 'string'],
                        'page'     => ['type' => 'integer'],
                        'per_page' => ['type' => 'integer'],
                    ],
                    'required'   => ['table_id'],
                ],
            ],
            [
                'name'        => 'list_charts',
                'description' => 'Lista los gráficos vinculados a una tabla o a todo el sitio.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'table_id' => ['type' => 'integer'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param mixed                $id
     * @param array<string, mixed> $params
     */
    private function handleToolCall(mixed $id, array $params): WP_REST_Response
    {
        $tool_name = sanitize_key((string) ($params['name'] ?? ''));
        $args      = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        try {
            $output = match ($tool_name) {
                'list_tables'      => $this->tables->list(['search' => (string) ($args['search'] ?? ''), 'per_page' => 50]),
                'get_table_schema' => $this->tables->find((int) ($args['table_id'] ?? 0)) ?? ['error' => 'Table not found'],
                'query_table_rows' => $this->executeQueryTool($args),
                'list_charts'      => $this->charts->list(!empty($args['table_id']) ? (int) $args['table_id'] : null),
                default            => null,
            };

            if ($output === null) {
                return $this->jsonRpcError($id, -32602, 'Unknown tool: ' . $tool_name);
            }

            return $this->jsonRpcResult($id, [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => wp_json_encode($output, JSON_UNESCAPED_UNICODE) ?: '{}',
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->jsonRpcError($id, -32000, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function executeQueryTool(array $args): array
    {
        $table = $this->tables->find((int) ($args['table_id'] ?? 0));
        if ($table === null) {
            return ['error' => 'Table not found'];
        }

        return $this->processor->process($table, [
            'search'   => (string) ($args['search'] ?? ''),
            'page'     => max(1, (int) ($args['page'] ?? 1)),
            'per_page' => min(100, max(1, (int) ($args['per_page'] ?? 25))),
        ]);
    }

    /**
     * @param mixed                $id
     * @param array<string, mixed> $result
     */
    private function jsonRpcResult(mixed $id, array $result): WP_REST_Response
    {
        return new WP_REST_Response([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => $result,
        ], 200);
    }

    private function jsonRpcError(mixed $id, int $code, string $message): WP_REST_Response
    {
        return new WP_REST_Response([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => [
                'code'    => $code,
                'message' => $message,
            ],
        ], 200);
    }
}
