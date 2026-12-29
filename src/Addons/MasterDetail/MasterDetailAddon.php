<?php
/**
 * Addon 1: Master-Detail Tables.
 *
 * Permite mostrar el detalle completo de una fila en Popup Modal, Página dedicada
 * o Custom Post Type mediante REST API y shortcode [tablaswp_detail].
 *
 * @package TablasWP\Addons\MasterDetail
 */

declare(strict_types=1);

namespace TablasWP\Addons\MasterDetail;

use TablasWP\Addons\AddonInterface;
use TablasWP\Api\TablesController;
use TablasWP\Tables\RowRepository;
use TablasWP\Tables\TableRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class MasterDetailAddon implements AddonInterface
{
    private TableRepository $tables;
    private RowRepository $rows;

    public function __construct(TableRepository $tables, RowRepository $rows)
    {
        $this->tables = $tables;
        $this->rows   = $rows;
    }

    public function getSlug(): string
    {
        return 'master_detail';
    }

    public function getName(): string
    {
        return __('Master-Detail Tables', 'tablaswp');
    }

    public function getDescription(): string
    {
        return __('Muestra vistas de detalle por fila en popup modal, página personalizada o CPT.', 'tablaswp');
    }

    public function getFeatureFlag(): string
    {
        return 'addon_master_detail';
    }

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
        add_shortcode('tablaswp_detail', [$this, 'renderDetailShortcode']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(TablesController::NAMESPACE, '/addons/master-detail/(?P<table_id>\d+)/(?P<row_id>\d+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'getRowDetail'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function getRowDetail(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $table_id = (int) $request->get_param('table_id');
        $row_id   = (int) $request->get_param('row_id');

        $table = $this->tables->find($table_id);
        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        if (!$this->rows->canUserAccessTable($table)) {
            return new WP_Error('tablaswp_forbidden', __('Acceso denegado a los detalles de esta fila.', 'tablaswp'), ['status' => 403]);
        }

        $row = $this->findRowById($table, $row_id);
        if ($row === null) {
            return new WP_Error('tablaswp_row_not_found', __('Fila no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        $md_cfg = is_array($table['settings']['master_detail'] ?? null) ? $table['settings']['master_detail'] : [];
        $mode   = sanitize_key((string) ($md_cfg['mode'] ?? 'modal')); // modal | page | cpt

        return new WP_REST_Response([
            'mode'     => $mode,
            'table_id' => $table_id,
            'row_id'   => $row_id,
            'fields'   => $this->formatDetailFields($table['columns'] ?? [], $row),
            'raw'      => $row,
        ], 200);
    }

    /**
     * Shortcode [tablaswp_detail] para páginas o CPTs de destino Master-Detail.
     * Reemplaza marcadores %columna% dentro del contenido o muestra una ficha estructurada.
     *
     * @param array<string, mixed>|string $atts
     */
    public function renderDetailShortcode(array|string $atts, ?string $content = null): string
    {
        $table_id = isset($_GET['twp_table']) ? (int) $_GET['twp_table'] : 0;
        $row_id   = isset($_GET['twp_row']) ? (int) $_GET['twp_row'] : 0;

        if ($table_id <= 0 || $row_id <= 0) {
            return '<div class="twp-alert twp-alert-warning">' . esc_html__('Selecciona un registro desde la tabla principal.', 'tablaswp') . '</div>';
        }

        $table = $this->tables->find($table_id);
        if ($table === null || !$this->rows->canUserAccessTable($table)) {
            return '<div class="twp-alert twp-alert-error">' . esc_html__('No tienes permisos para ver este detalle.', 'tablaswp') . '</div>';
        }

        $row = $this->findRowById($table, $row_id);
        if ($row === null) {
            return '<div class="twp-alert twp-alert-error">' . esc_html__('Registro de detalle no encontrado.', 'tablaswp') . '</div>';
        }

        if ($content !== null && trim($content) !== '') {
            $rendered = preg_replace_callback(
                '/%([a-zA-Z0-9_\-]+)%/',
                static fn(array $m): string => esc_html((string) ($row[$m[1]] ?? '')),
                $content
            );
            return '<div class="twp-master-detail-view">' . wp_kses_post((string) $rendered) . '</div>';
        }

        $fields = $this->formatDetailFields($table['columns'] ?? [], $row);
        $html   = '<div class="twp-container twp-master-detail-view" style="padding:1.25rem;"><dl>';
        foreach ($fields as $field) {
            $html .= '<dt><strong>' . esc_html($field['label']) . '</strong></dt>';
            $html .= '<dd style="margin:0 0 0.75rem 0;">' . wp_kses_post((string) $field['value']) . '</dd>';
        }
        $html .= '</dl></div>';

        return $html;
    }

    /**
     * @param array<string, mixed> $table
     * @return array<string, mixed>|null
     */
    private function findRowById(array $table, int $row_id): ?array
    {
        $res = $this->rows->query($table, ['page' => 1, 'per_page' => 500]);
        foreach ($res['rows'] as $entry) {
            if ((int) ($entry['_row_id'] ?? 0) === $row_id) {
                return is_array($entry['data'] ?? null) ? $entry['data'] : [];
            }
        }
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $columns
     * @param array<string, mixed>             $row
     * @return array<int, array{key: string, label: string, value: mixed}>
     */
    private function formatDetailFields(array $columns, array $row): array
    {
        $fields = [];
        foreach ($columns as $col) {
            $key      = (string) ($col['orig_header'] ?? '');
            $fields[] = [
                'key'   => $key,
                'label' => (string) ($col['display_header'] ?? $key),
                'value' => $row[$key] ?? '',
            ];
        }
        return $fields;
    }
}
