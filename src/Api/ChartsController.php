<?php
/**
 * Controlador REST API (tablaswp/v1) para gestión y datos dinámicos de Gráficos.
 *
 * @package TablasWP\Api
 */

declare(strict_types=1);

namespace TablasWP\Api;

use TablasWP\Charts\ChartDataTransformer;
use TablasWP\Charts\ChartRepository;
use TablasWP\Security\LicenseManager;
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

final class ChartsController
{
    private ChartRepository $charts;
    private ChartDataTransformer $transformer;
    private TableRepository $tables;
    private RowRepository $rows;
    private ServerSideProcessor $processor;
    private LicenseManager $license;

    public function __construct(
        ChartRepository $charts,
        ChartDataTransformer $transformer,
        TableRepository $tables,
        RowRepository $rows,
        ServerSideProcessor $processor,
        LicenseManager $license
    ) {
        $this->charts      = $charts;
        $this->transformer = $transformer;
        $this->tables      = $tables;
        $this->rows        = $rows;
        $this->processor   = $processor;
        $this->license     = $license;
    }

    public function registerRoutes(): void
    {
        register_rest_route(TablesController::NAMESPACE, '/charts', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'listCharts'],
                'permission_callback' => [$this, 'canManageCharts'],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'createChart'],
                'permission_callback' => [$this, 'canWriteCharts'],
            ],
        ]);

        register_rest_route(TablesController::NAMESPACE, '/charts/(?P<id>\d+)', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'getChart'],
                'permission_callback' => [$this, 'canManageCharts'],
            ],
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [$this, 'updateChart'],
                'permission_callback' => [$this, 'canWriteCharts'],
            ],
            [
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => [$this, 'deleteChart'],
                'permission_callback' => [$this, 'canWriteCharts'],
            ],
        ]);

        register_rest_route(TablesController::NAMESPACE, '/charts/(?P<id>\d+)/data', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'getChartData'],
            'permission_callback' => '__return_true', // RBAC verificado contra la tabla padre en callback.
        ]);
    }

    public function canManageCharts(): bool
    {
        return current_user_can('manage_options') || current_user_can('tablaswp_manage_charts');
    }

    public function canWriteCharts(): bool|WP_Error
    {
        if (!$this->license->canCreateOrEdit()) {
            return new WP_Error('tablaswp_license_required', __('Activa tu licencia de TablasWP para crear o editar gráficos.', 'tablaswp'), ['status' => 403]);
        }

        return $this->canManageCharts();
    }

    public function listCharts(WP_REST_Request $request): WP_REST_Response
    {
        $table_id = (int) $request->get_param('table_id');
        return new WP_REST_Response($this->charts->list($table_id > 0 ? $table_id : null), 200);
    }

    public function getChart(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $chart = $this->charts->find((int) $request->get_param('id'));
        if ($chart === null) {
            return new WP_Error('tablaswp_chart_not_found', __('Gráfico no encontrado.', 'tablaswp'), ['status' => 404]);
        }

        return new WP_REST_Response($chart, 200);
    }

    public function createChart(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $params = $request->get_json_params();
        $data   = is_array($params) ? $params : $request->get_params();

        $engine = sanitize_key((string) ($data['engine'] ?? 'chartjs'));
        if (in_array($engine, ['highcharts', 'apexcharts'], true) && !$this->license->hasFeature('charts_premium')) {
            return new WP_Error('tablaswp_charts_premium_required', __('Highcharts y ApexCharts requieren licencia activa.', 'tablaswp'), ['status' => 403]);
        }

        $id = $this->charts->create($data);
        if ($id <= 0) {
            return new WP_Error('tablaswp_chart_create_failed', __('No se pudo crear el gráfico.', 'tablaswp'), ['status' => 500]);
        }

        return new WP_REST_Response($this->charts->find($id), 201);
    }

    public function updateChart(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id     = (int) $request->get_param('id');
        $params = $request->get_json_params();
        $data   = is_array($params) ? $params : $request->get_params();

        if (!$this->charts->update($id, $data)) {
            return new WP_Error('tablaswp_chart_update_failed', __('No se pudo actualizar el gráfico.', 'tablaswp'), ['status' => 400]);
        }

        return new WP_REST_Response($this->charts->find($id), 200);
    }

    public function deleteChart(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        if (!$this->charts->delete($id)) {
            return new WP_Error('tablaswp_chart_delete_failed', __('Gráfico no encontrado.', 'tablaswp'), ['status' => 404]);
        }

        return new WP_REST_Response(['deleted' => true, 'id' => $id], 200);
    }

    public function getChartData(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $chart = $this->charts->find((int) $request->get_param('id'));
        if ($chart === null) {
            return new WP_Error('tablaswp_chart_not_found', __('Gráfico no encontrado.', 'tablaswp'), ['status' => 404]);
        }

        $table = $this->tables->find((int) $chart['table_id']);
        if ($table === null) {
            return new WP_Error('tablaswp_table_not_found', __('Tabla padre no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        if (!$this->rows->canUserAccessTable($table)) {
            return new WP_Error('tablaswp_forbidden', __('No tienes permisos para acceder a los datos de este gráfico.', 'tablaswp'), ['status' => 403]);
        }

        $processed = $this->processor->process($table, [
            'page'     => 1,
            'per_page' => 500,
            'search'   => (string) ($request->get_param('search') ?? ''),
        ]);

        $transformed = $this->transformer->transform($processed['data'], $chart);

        return new WP_REST_Response([
            'chart'  => $chart,
            'labels' => $transformed['labels'],
            'series' => $transformed['series'],
        ], 200);
    }
}
