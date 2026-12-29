<?php
/**
 * Addon 2: Powerful Filters.
 *
 * Provee filtros en cascada dependientes, rangos numéricos/fecha dinámicos y
 * modo de ocultamiento previo de la tabla hasta aplicar al menos un filtro.
 *
 * @package TablasWP\Addons\PowerfulFilters
 */

declare(strict_types=1);

namespace TablasWP\Addons\PowerfulFilters;

use TablasWP\Addons\AddonInterface;
use TablasWP\Api\TablesController;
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

final class PowerfulFiltersAddon implements AddonInterface
{
    private TableRepository $tables;
    private RowRepository $rows;
    private ServerSideProcessor $processor;

    public function __construct(
        TableRepository $tables,
        RowRepository $rows,
        ServerSideProcessor $processor
    ) {
        $this->tables    = $tables;
        $this->rows      = $rows;
        $this->processor = $processor;
    }

    public function getSlug(): string
    {
        return 'powerful_filters';
    }

    public function getName(): string
    {
        return __('Powerful Filters', 'tablaswp');
    }

    public function getDescription(): string
    {
        return __('Filtros en cascada, rangos avanzados y ocultamiento previo de tabla hasta filtrar.', 'tablaswp');
    }

    public function getFeatureFlag(): string
    {
        return 'addon_powerful_filters';
    }

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(TablesController::NAMESPACE, '/addons/powerful-filters/(?P<table_id>\d+)/cascade', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'getCascadeOptions'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Calcula valores únicos disponibles para cada columna filtrable respetando los filtros
     * ya seleccionados (filtros en cascada) + límites min/max para columnas numéricas.
     */
    public function getCascadeOptions(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $table_id = (int) $request->get_param('table_id');
        $table    = $this->tables->find($table_id);

        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        if (!$this->rows->canUserAccessTable($table)) {
            return new WP_Error('tablaswp_forbidden', __('Acceso denegado.', 'tablaswp'), ['status' => 403]);
        }

        $params  = $request->get_json_params();
        $filters = is_array($params['filters'] ?? null) ? $params['filters'] : [];

        $processed = $this->processor->process($table, [
            'page'     => 1,
            'per_page' => 500,
            'filters'  => $filters,
        ]);

        $pf_cfg     = is_array($table['settings']['powerful_filters'] ?? null) ? $table['settings']['powerful_filters'] : [];
        $hide_first = !empty($pf_cfg['hide_table_before_filter']);
        $facets     = [];

        foreach ($processed['columns'] as $col) {
            if (empty($col['filterable'])) {
                continue;
            }

            $key    = (string) $col['orig_header'];
            $type   = (string) ($col['column_type'] ?? 'string');
            $values = [];

            foreach ($processed['data'] as $row) {
                $v = isset($row[$key]) ? trim(wp_strip_all_tags((string) $row[$key])) : '';
                if ($v !== '') {
                    $values[$v] = true;
                }
            }

            $unique = array_keys($values);
            sort($unique, SORT_NATURAL | SORT_FLAG_CASE);

            $facet = [
                'type'    => $type,
                'options' => array_slice($unique, 0, 200),
            ];

            if (in_array($type, ['int', 'float'], true) && $unique !== []) {
                $nums         = array_map('floatval', $unique);
                $facet['min'] = min($nums);
                $facet['max'] = max($nums);
            }

            $facets[$key] = $facet;
        }

        return new WP_REST_Response([
            'hide_table_before_filter' => $hide_first,
            'has_active_filters'       => $filters !== [],
            'facets'                   => $facets,
        ], 200);
    }
}
