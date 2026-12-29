<?php
/**
 * Controlador REST API (tablaswp/v1) para CRUD de tablas, filas, sincronización
 * de fuentes de datos e invalidación de caché por Webhook firmado.
 *
 * Aplica verificación estricta de permisos (RBAC + LicenseManager) y sanitización.
 *
 * @package TablasWP\Api
 */

declare(strict_types=1);

namespace TablasWP\Api;

use TablasWP\DataSources\DataSourceFactory;
use TablasWP\Security\LicenseManager;
use TablasWP\Tables\CacheManager;
use TablasWP\Tables\RowRepository;
use TablasWP\Tables\ServerSideProcessor;
use TablasWP\Tables\TableRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class TablesController
{
    public const NAMESPACE = 'tablaswp/v1';

    private TableRepository $tables;
    private RowRepository $rows;
    private CacheManager $cache;
    private DataSourceFactory $sources;
    private LicenseManager $license;
    private ServerSideProcessor $server_side;

    public function __construct(
        TableRepository $tables,
        RowRepository $rows,
        CacheManager $cache,
        DataSourceFactory $sources,
        LicenseManager $license,
        ServerSideProcessor $server_side
    ) {
        $this->tables      = $tables;
        $this->rows        = $rows;
        $this->cache       = $cache;
        $this->sources     = $sources;
        $this->license     = $license;
        $this->server_side = $server_side;
    }

    /**
     * Registra todas las rutas REST de Fase 2.
     */
    public function registerRoutes(): void
    {
        // Listar y crear tablas.
        register_rest_route(self::NAMESPACE, '/tables', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'listTables'],
                'permission_callback' => [$this, 'canReadAdminTables'],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'createTable'],
                'permission_callback' => [$this, 'canCreateTables'],
            ],
        ]);

        // Obtener, actualizar y eliminar una tabla específica.
        register_rest_route(self::NAMESPACE, '/tables/(?P<id>\d+)', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getTable'],
                'permission_callback' => [$this, 'canReadAdminTables'],
            ],
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$this, 'updateTable'],
                'permission_callback' => [$this, 'canEditTables'],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$this, 'deleteTable'],
                'permission_callback' => [$this, 'canDeleteTables'],
            ],
        ]);

        // Consultar y crear filas de una tabla.
        register_rest_route(self::NAMESPACE, '/tables/(?P<id>\d+)/rows', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getTableRows'],
                'permission_callback' => '__return_true', // RBAC fino aplicado en callback según tabla/roles.
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'createRow'],
                'permission_callback' => [$this, 'canEditRows'],
            ],
        ]);

        // Editar o eliminar una fila específica.
        register_rest_route(self::NAMESPACE, '/tables/(?P<id>\d+)/rows/(?P<row_id>\d+)', [
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$this, 'updateRow'],
                'permission_callback' => [$this, 'canEditRows'],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$this, 'deleteRow'],
                'permission_callback' => [$this, 'canEditRows'],
            ],
        ]);

        // Procesamiento Server-Side (búsqueda, filtros por columna, ordenamiento, paginación, fórmulas y totales).
        register_rest_route(self::NAMESPACE, '/tables/(?P<id>\d+)/query', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'queryTableServerSide'],
            'permission_callback' => '__return_true', // RBAC validado dentro del callback según configuración de la tabla.
        ]);

        // Importación masiva de filas y columnas (CSV, TXT, TSV, JSON).
        register_rest_route(self::NAMESPACE, '/tables/(?P<id>\d+)/import', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'importTableData'],
            'permission_callback' => [$this, 'canEditTables'],
        ]);

        // Probar conector de fuente de datos y sincronizar caché.
        register_rest_route(self::NAMESPACE, '/sources/test', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'testDataSource'],
            'permission_callback' => [$this, 'canEditTables'],
        ]);

        register_rest_route(self::NAMESPACE, '/tables/(?P<id>\d+)/sync', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'syncTable'],
            'permission_callback' => [$this, 'canEditTables'],
        ]);

        // Webhook firmado (HMAC-SHA256) para invalidar caché desde servicios externos (Sheets, Airtable, CI/CD).
        register_rest_route(self::NAMESPACE, '/webhooks/refresh/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'handleRefreshWebhook'],
            'permission_callback' => [$this, 'verifyWebhookSignature'],
        ]);
    }

    public function canReadAdminTables(): bool
    {
        return current_user_can('manage_options') || current_user_can('tablaswp_edit_tables');
    }

    public function canCreateTables(): bool|WP_Error
    {
        if (!$this->license->canCreateOrEdit()) {
            return new WP_Error('tablaswp_license_required', __('Activa tu licencia de TablasWP para crear tablas.', 'tablaswp'), ['status' => 403]);
        }

        return current_user_can('manage_options') || current_user_can('tablaswp_create_tables');
    }

    public function canEditTables(): bool|WP_Error
    {
        if (!$this->license->canCreateOrEdit()) {
            return new WP_Error('tablaswp_license_required', __('Activa tu licencia de TablasWP para editar tablas.', 'tablaswp'), ['status' => 403]);
        }

        return current_user_can('manage_options') || current_user_can('tablaswp_edit_tables');
    }

    public function canDeleteTables(): bool|WP_Error
    {
        if (!$this->license->canCreateOrEdit()) {
            return new WP_Error('tablaswp_license_required', __('Licencia inactiva.', 'tablaswp'), ['status' => 403]);
        }

        return current_user_can('manage_options') || current_user_can('tablaswp_delete_tables');
    }

    public function canEditRows(): bool|WP_Error
    {
        if (!$this->license->canCreateOrEdit()) {
            return new WP_Error('tablaswp_license_required', __('Licencia inactiva para edición de filas.', 'tablaswp'), ['status' => 403]);
        }

        return current_user_can('manage_options') || current_user_can('tablaswp_edit_tables') || current_user_can('tablaswp_edit_rows');
    }

    public function listTables(WP_REST_Request $request): WP_REST_Response
    {
        $result = $this->tables->list([
            'page'       => (int) $request->get_param('page'),
            'per_page'   => (int) ($request->get_param('per_page') ?: 20),
            'search'     => (string) ($request->get_param('search') ?? ''),
            'table_type' => (string) ($request->get_param('table_type') ?? ''),
            'status'     => (string) ($request->get_param('status') ?? ''),
        ]);

        return new WP_REST_Response($result, 200);
    }

    public function getTable(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $table = $this->tables->find((int) $request->get_param('id'));
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        return new WP_REST_Response($table, 200);
    }

    public function createTable(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params   = $request->get_json_params();
        $data     = is_array($params) ? $params : $request->get_params();
        $table_id = $this->tables->create($data);

        if ($table_id <= 0) {
            return new WP_Error('tablaswp_create_failed', __('No se pudo crear la tabla.', 'tablaswp'), ['status' => 500]);
        }

        $table = $this->tables->find($table_id);
        if ($table !== null && (int) $table['auto_refresh'] > 0) {
            $this->cache->scheduleRefresh($table_id, (int) $table['auto_refresh']);
        }

        return new WP_REST_Response($table, 201);
    }

    public function updateTable(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id     = (int) $request->get_param('id');
        $params = $request->get_json_params();
        $data   = is_array($params) ? $params : $request->get_params();

        if (!$this->tables->update($id, $data)) {
            return new WP_Error('tablaswp_update_failed', __('No se pudo actualizar la tabla.', 'tablaswp'), ['status' => 400]);
        }

        $this->cache->invalidate($id);
        $table = $this->tables->find($id);
        if ($table !== null) {
            $this->cache->scheduleRefresh($id, (int) $table['auto_refresh']);
        }

        return new WP_REST_Response($table, 200);
    }

    public function deleteTable(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        $this->cache->invalidate($id);
        $this->cache->scheduleRefresh($id, 0);

        if (!$this->tables->delete($id)) {
            return new WP_Error('tablaswp_delete_failed', __('Tabla no encontrada o no se pudo eliminar.', 'tablaswp'), ['status' => 404]);
        }

        return new WP_REST_Response(['deleted' => true, 'id' => $id], 200);
    }

    public function getTableRows(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id    = (int) $request->get_param('id');
        $table = $this->tables->find($id);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        if (!$this->rows->canUserAccessTable($table)) {
            return new WP_Error('tablaswp_forbidden', __('No tienes permisos para ver esta tabla.', 'tablaswp'), ['status' => 403]);
        }

        $ttl      = (int) $table['cache_ttl'];
        $use_cache = $ttl > 0 && empty($table['user_only_rows']) && empty($request->get_param('search'));

        if ($use_cache) {
            $cached = $this->cache->get($id, 'rows');
            if ($cached !== null) {
                return new WP_REST_Response($cached, 200);
            }
        }

        try {
            $connector = $this->sources->make((string) $table['table_type']);
            $payload   = $connector->fetch(
                is_array($table['source_config']) ? $table['source_config'] : [],
                [
                    'table'     => $table,
                    'page'      => (int) ($request->get_param('page') ?: 1),
                    'per_page'  => (int) ($request->get_param('per_page') ?: 25),
                    'search'    => (string) ($request->get_param('search') ?? ''),
                    'order_dir' => (string) ($request->get_param('order_dir') ?? 'ASC'),
                ]
            );
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_source_error', $e->getMessage(), ['status' => 400]);
        }

        if ($use_cache) {
            $this->cache->set($id, $payload, $ttl, 'rows');
        }

        return new WP_REST_Response($payload, 200);
    }

    public function createRow(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id    = (int) $request->get_param('id');
        $table = $this->tables->find($id, false);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        $params   = $request->get_json_params();
        $row_data = is_array($params['data'] ?? null) ? $params['data'] : (is_array($params) ? $params : []);
        $row_id   = $this->rows->insert($id, $row_data);

        if ($row_id <= 0) {
            return new WP_Error('tablaswp_row_insert_failed', __('No se pudo insertar la fila.', 'tablaswp'), ['status' => 400]);
        }

        $this->cache->invalidate($id);

        return new WP_REST_Response(['id' => $row_id, 'table_id' => $id], 201);
    }

    public function updateRow(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id     = (int) $request->get_param('id');
        $row_id = (int) $request->get_param('row_id');
        $table  = $this->tables->find($id, false);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        $params   = $request->get_json_params();
        $row_data = is_array($params['data'] ?? null) ? $params['data'] : (is_array($params) ? $params : []);

        if (!$this->rows->update($table, $row_id, $row_data)) {
            return new WP_Error('tablaswp_row_update_denied', __('No se pudo actualizar la fila o no tienes permisos sobre ella.', 'tablaswp'), ['status' => 403]);
        }

        $this->cache->invalidate($id);

        return new WP_REST_Response(['updated' => true, 'id' => $row_id], 200);
    }

    public function deleteRow(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id     = (int) $request->get_param('id');
        $row_id = (int) $request->get_param('row_id');
        $table  = $this->tables->find($id, false);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        if (!$this->rows->delete($table, $row_id)) {
            return new WP_Error('tablaswp_row_delete_denied', __('No se pudo eliminar la fila o no tienes permisos.', 'tablaswp'), ['status' => 403]);
        }

        $this->cache->invalidate($id);

        return new WP_REST_Response(['deleted' => true, 'id' => $row_id], 200);
    }

    public function queryTableServerSide(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id    = (int) $request->get_param('id');
        $table = $this->tables->find($id);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        if (!$this->rows->canUserAccessTable($table)) {
            return new WP_Error('tablaswp_forbidden', __('No tienes permisos para ver esta tabla.', 'tablaswp'), ['status' => 403]);
        }

        $params = $request->get_json_params();
        $query  = is_array($params) ? $params : $request->get_params();

        try {
            $result = $this->server_side->process($table, $query);
            return new WP_REST_Response($result, 200);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_query_error', $e->getMessage(), ['status' => 400]);
        }
    }

    public function importTableData(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id    = (int) $request->get_param('id');
        $table = $this->tables->find($id);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        $params  = $request->get_json_params();
        $mode    = sanitize_key((string) ($params['mode'] ?? 'replace')); // replace | append
        $columns = is_array($params['columns'] ?? null) ? $params['columns'] : [];
        $rows    = is_array($params['rows'] ?? null) ? $params['rows'] : [];

        if ($columns !== []) {
            $this->tables->saveColumns($id, $columns);
        }

        // Asegurar que la tabla con datos importados quede respaldada en BD local (simple),
        // respetando la preferencia del usuario sobre edición en frontend.
        $this->tables->update($id, [
            'table_type' => 'simple',
        ]);

        $imported = 0;
        if ($mode === 'append') {
            foreach ($rows as $row) {
                if (is_array($row) && $this->rows->insert($id, $row) > 0) {
                    $imported++;
                }
            }
        } else {
            $imported = $this->rows->replaceAll($id, $rows);
        }

        $this->cache->invalidate($id);

        return new WP_REST_Response([
            'imported' => $imported,
            'columns'  => count($columns),
            'mode'     => $mode,
            'table'    => $this->tables->find($id),
        ], 200);
    }

    public function testDataSource(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params = $request->get_json_params();
        $type   = sanitize_key((string) ($params['table_type'] ?? ''));
        $config = is_array($params['source_config'] ?? null) ? $params['source_config'] : [];

        try {
            $connector = $this->sources->make($type);
            $result    = $connector->testConnection($config);
            return new WP_REST_Response($result, $result['ok'] ? 200 : 400);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_source_test_error', $e->getMessage(), ['status' => 400]);
        }
    }

    public function syncTable(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id    = (int) $request->get_param('id');
        $table = $this->tables->find($id);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        $this->cache->invalidate($id);

        try {
            $connector = $this->sources->make((string) $table['table_type']);
            $payload   = $connector->fetch(is_array($table['source_config']) ? $table['source_config'] : [], ['table' => $table]);

            if (!empty($payload['columns']) && empty($table['columns'])) {
                $this->tables->saveColumns($id, $payload['columns']);
            }

            if ((int) $table['cache_ttl'] > 0) {
                $this->cache->set($id, $payload, (int) $table['cache_ttl'], 'rows');
            }

            return new WP_REST_Response([
                'synced'  => true,
                'columns' => count($payload['columns']),
                'total'   => $payload['total'],
            ], 200);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_sync_error', $e->getMessage(), ['status' => 400]);
        }
    }

    /**
     * Valida la firma HMAC-SHA256 del webhook usando el secreto propio de WordPress.
     */
    public function verifyWebhookSignature(WP_REST_Request $request): bool
    {
        $sig = (string) $request->get_header('X-TablasWP-Signature');
        $id  = (int) $request->get_param('id');
        if ($sig === '' || $id <= 0) {
            return false;
        }

        $secret   = wp_salt('auth');
        $expected = hash_hmac('sha256', 'refresh:' . $id . ':' . $request->get_body(), $secret);

        return hash_equals($expected, $sig);
    }

    public function handleRefreshWebhook(WP_REST_Request $request): WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $this->cache->invalidate($id);

        return new WP_REST_Response(['refreshed' => true, 'table_id' => $id], 200);
    }
}
