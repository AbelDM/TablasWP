<?php
/**
 * Controlador REST API (tablaswp/v1) para TablasWP AI (borradores y guardado)
 * y el Endpoint MCP (Model Context Protocol).
 *
 * @package TablasWP\Api
 */

declare(strict_types=1);

namespace TablasWP\Api;

use TablasWP\AI\AiAssistantService;
use TablasWP\AI\McpEndpoint;
use TablasWP\Security\LicenseManager;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class AiController
{
    private AiAssistantService $ai;
    private McpEndpoint $mcp;
    private LicenseManager $license;

    public function __construct(
        AiAssistantService $ai,
        McpEndpoint $mcp,
        LicenseManager $license
    ) {
        $this->ai      = $ai;
        $this->mcp     = $mcp;
        $this->license = $license;
    }

    public function registerRoutes(): void
    {
        register_rest_route(TablesController::NAMESPACE, '/ai/draft/table', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'draftTable'],
            'permission_callback' => [$this, 'canUseAi'],
        ]);

        register_rest_route(TablesController::NAMESPACE, '/ai/draft/sql', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'draftSql'],
            'permission_callback' => [$this, 'canUseAi'],
        ]);

        register_rest_route(TablesController::NAMESPACE, '/ai/draft/chart', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'draftChart'],
            'permission_callback' => [$this, 'canUseAi'],
        ]);

        register_rest_route(TablesController::NAMESPACE, '/ai/draft/commit', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'commitDraft'],
            'permission_callback' => [$this, 'canUseAi'],
        ]);

        // Endpoint MCP JSON-RPC 2.0 (activable/desactivable desde Ajustes + Bearer Token cifrado).
        register_rest_route(TablesController::NAMESPACE, '/mcp', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this->mcp, 'handleRequest'],
            'permission_callback' => [$this->mcp, 'checkPermission'],
        ]);
    }

    public function canUseAi(): bool|WP_Error
    {
        if (!$this->license->hasFeature('ai_assistant')) {
            return new WP_Error('tablaswp_ai_unlicensed', __('TablasWP AI requiere una licencia activa.', 'tablaswp'), ['status' => 403]);
        }

        return current_user_can('manage_options') || current_user_can('tablaswp_use_ai');
    }

    public function draftTable(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params = $request->get_json_params();
        $prompt = is_array($params) ? (string) ($params['prompt'] ?? '') : '';

        try {
            return new WP_REST_Response($this->ai->generateTableDraft($prompt), 200);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_ai_error', $e->getMessage(), ['status' => 400]);
        }
    }

    public function draftSql(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params = $request->get_json_params();
        $prompt = is_array($params) ? (string) ($params['prompt'] ?? '') : '';

        try {
            return new WP_REST_Response($this->ai->generateSqlDraft($prompt), 200);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_ai_error', $e->getMessage(), ['status' => 400]);
        }
    }

    public function draftChart(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params   = $request->get_json_params();
        $table_id = is_array($params) ? (int) ($params['table_id'] ?? 0) : 0;
        $prompt   = is_array($params) ? (string) ($params['prompt'] ?? '') : '';

        try {
            return new WP_REST_Response($this->ai->suggestChartDraft($table_id, $prompt), 200);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_ai_error', $e->getMessage(), ['status' => 400]);
        }
    }

    public function commitDraft(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params = $request->get_json_params();
        $draft  = is_array($params) ? $params : [];

        try {
            return new WP_REST_Response($this->ai->commitDraft($draft), 201);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_ai_commit_error', $e->getMessage(), ['status' => 400]);
        }
    }
}
