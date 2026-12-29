<?php
/**
 * Renderizador de Shortcode [tablaswp_chart id="1"] con carga bajo demanda
 * de motores de gráficos (Google Charts, Chart.js, Highcharts y ApexCharts).
 *
 * @package TablasWP\Charts
 */

declare(strict_types=1);

namespace TablasWP\Charts;

use TablasWP\Security\LicenseManager;
use TablasWP\Tables\RowRepository;
use TablasWP\Tables\TableRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ChartRenderer
{
    private const ENGINE_SCRIPTS = [
        'google'     => 'https://www.gstatic.com/charts/loader.js',
        'chartjs'    => 'https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js',
        'highcharts' => 'https://code.highcharts.com/highcharts.js',
        'apexcharts' => 'https://cdn.jsdelivr.net/npm/apexcharts@3.49.2/dist/apexcharts.min.js',
    ];

    private ChartRepository $charts;
    private TableRepository $tables;
    private RowRepository $rows;
    private LicenseManager $license;

    public function __construct(
        ChartRepository $charts,
        TableRepository $tables,
        RowRepository $rows,
        LicenseManager $license
    ) {
        $this->charts  = $charts;
        $this->tables  = $tables;
        $this->rows    = $rows;
        $this->license = $license;
    }

    public function register(): void
    {
        add_shortcode('tablaswp_chart', [$this, 'renderShortcode']);
    }

    /**
     * Renderiza [tablaswp_chart id="1"].
     *
     * @param array<string, mixed>|string $atts
     */
    public function renderShortcode(array|string $atts): string
    {
        $atts = shortcode_atts(['id' => 0], is_array($atts) ? $atts : [], 'tablaswp_chart');
        $id   = (int) $atts['id'];

        $chart = $this->charts->find($id);
        if ($chart === null) {
            return '<div class="twp-alert twp-alert-error">' . esc_html__('TablasWP: Gráfico no encontrado.', 'tablaswp') . '</div>';
        }

        $table = $this->tables->find((int) $chart['table_id'], false);
        if ($table === null || !$this->rows->canUserAccessTable($table)) {
            return '<div class="twp-alert twp-alert-warning">' . esc_html__('No tienes permisos para ver este gráfico.', 'tablaswp') . '</div>';
        }

        $engine = (string) $chart['engine'];
        if (in_array($engine, ['highcharts', 'apexcharts'], true) && !$this->license->hasFeature('charts_premium')) {
            return '<div class="twp-alert twp-alert-warning">' . esc_html__('Este motor de gráficos requiere una licencia activa de TablasWP.', 'tablaswp') . '</div>';
        }

        $this->enqueueEngineScript($engine);

        wp_enqueue_style('tablaswp-frontend');
        if (wp_script_is('tablaswp-frontend', 'registered')) {
            wp_enqueue_script('tablaswp-frontend');
        }

        $client_config = [
            'chartId'         => (int) $chart['id'],
            'tableId'         => (int) $chart['table_id'],
            'title'           => (string) $chart['title'],
            'engine'          => $engine,
            'chartType'       => (string) $chart['chart_type'],
            'followFiltering' => (bool) $chart['follow_filtering'],
            'groupData'       => (bool) $chart['group_data'],
            'seriesConfig'    => $chart['series_config'],
            'options'         => $chart['options'],
            'restUrl'         => esc_url_raw(rest_url('tablaswp/v1')),
            'nonce'           => wp_create_nonce('wp_rest'),
        ];

        $height = isset($chart['options']['height']) ? max(200, (int) $chart['options']['height']) : 380;

        return sprintf(
            '<div id="tablaswp-chart-%d" class="tablaswp-chart-mount twp-container" style="min-height:%dpx;padding:1rem;" data-chart-config="%s"></div>',
            (int) $chart['id'],
            $height,
            esc_attr(wp_json_encode($client_config) ?: '{}')
        );
    }

    private function enqueueEngineScript(string $engine): void
    {
        if (!isset(self::ENGINE_SCRIPTS[$engine])) {
            return;
        }

        $url = apply_filters('tablaswp_chart_engine_script_url', self::ENGINE_SCRIPTS[$engine], $engine);
        if (is_string($url) && $url !== '') {
            wp_enqueue_script('tablaswp-chart-engine-' . $engine, esc_url_raw($url), [], TABLASWP_VERSION, true);
        }
    }
}
