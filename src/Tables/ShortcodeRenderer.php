<?php
/**
 * Renderizador de Shortcode [tablaswp id="1" skin="material"] y gestor de assets frontend.
 *
 * @package TablasWP\Tables
 */

declare(strict_types=1);

namespace TablasWP\Tables;

use TablasWP\Security\LicenseManager;

if (!defined('ABSPATH')) {
    exit;
}

final class ShortcodeRenderer
{
    public const AVAILABLE_SKINS = [
        'material',
        'light',
        'dark',
        'minimal',
        'prism',
        'aurora',
        'editorial',
    ];

    private TableRepository $tables;
    private RowRepository $rows;
    private LicenseManager $license;

    public function __construct(
        TableRepository $tables,
        RowRepository $rows,
        LicenseManager $license
    ) {
        $this->tables  = $tables;
        $this->rows    = $rows;
        $this->license = $license;
    }

    /**
     * Registra el shortcode [tablaswp] y los assets de frontend.
     */
    public function register(): void
    {
        add_shortcode('tablaswp', [$this, 'renderShortcode']);
        add_action('wp_enqueue_scripts', [$this, 'registerAssets']);
    }

    /**
     * Registra estilos (7 Skins) y bundle compilado de React/Vite (con fallback al CSS fuente).
     */
    public function registerAssets(): void
    {
        $dist_css = TABLASWP_PATH . 'assets/dist/frontend.css';
        $css_url  = is_readable($dist_css)
            ? TABLASWP_URL . 'assets/dist/frontend.css'
            : TABLASWP_URL . 'assets/src/skins.css';

        wp_register_style('tablaswp-frontend', $css_url, [], TABLASWP_VERSION);

        $dist_js = TABLASWP_PATH . 'assets/dist/frontend.js';
        if (is_readable($dist_js)) {
            wp_register_script('tablaswp-frontend', TABLASWP_URL . 'assets/dist/frontend.js', [], TABLASWP_VERSION, true);
        }
    }

    /**
     * Renderiza [tablaswp id="1"] o [tablaswp slug="mi-tabla" skin="aurora"].
     *
     * @param array<string, mixed>|string $atts
     */
    public function renderShortcode(array|string $atts): string
    {
        $atts = shortcode_atts(
            [
                'id'   => 0,
                'slug' => '',
                'skin' => '',
            ],
            is_array($atts) ? $atts : [],
            'tablaswp'
        );

        $table = (int) $atts['id'] > 0
            ? $this->tables->find((int) $atts['id'])
            : ($atts['slug'] !== '' ? $this->tables->findBySlug((string) $atts['slug']) : null);

        if ($table === null) {
            return '<div class="twp-alert twp-alert-error">' . esc_html__('TablasWP: Tabla no encontrada.', 'tablaswp') . '</div>';
        }

        if (!$this->rows->canUserAccessTable($table)) {
            return '<div class="twp-alert twp-alert-warning">' . esc_html__('No tienes permisos para visualizar esta tabla.', 'tablaswp') . '</div>';
        }

        $skin = sanitize_key((string) ($atts['skin'] !== '' ? $atts['skin'] : ($table['skin'] ?? 'material')));
        if (!in_array($skin, self::AVAILABLE_SKINS, true)) {
            $skin = 'material';
        }

        wp_enqueue_style('tablaswp-frontend');
        if (wp_script_is('tablaswp-frontend', 'registered')) {
            wp_enqueue_script('tablaswp-frontend');
        }

        $columns          = is_array($table['columns'] ?? null) ? $table['columns'] : [];
        $has_editable_col = $columns === [] || count(array_filter(
            $columns,
            static fn(array $c): bool => !empty($c['editable']) && ($c['column_type'] ?? '') !== 'formula'
        )) > 0;

        $can_edit_rows = $this->license->canCreateOrEdit()
            && !empty($table['editable'])
            && $has_editable_col
            && (current_user_can('manage_options') || current_user_can('tablaswp_edit_tables') || current_user_can('tablaswp_edit_rows'));

        $settings = is_array($table['settings'] ?? null) ? $table['settings'] : [];

        $client_config = [
            'tableId'       => (int) $table['id'],
            'title'         => (string) $table['title'],
            'showTitle'     => !array_key_exists('show_title', $settings) || !empty($settings['show_title']),
            'skin'          => $skin,
            'serverSide'    => (bool) $table['server_side'],
            'editable'      => $can_edit_rows,
            'inlineEditing' => $can_edit_rows && !empty($table['inline_editing']),
            'responsive'    => (bool) $table['responsive'],
            'perPage'       => (int) ($settings['rows_per_page'] ?? 25),
            'tableTools'    => $settings['table_tools'] ?? ['copy', 'csv', 'txt', 'excel', 'json', 'print'],
            'texts'         => is_array($settings['texts'] ?? null) ? $settings['texts'] : [],
            'buttonIcons'   => is_array($settings['button_icons'] ?? null) ? $settings['button_icons'] : [],
            'styleConfig'   => is_array($settings['style_config'] ?? null) ? $settings['style_config'] : [],
            'columns'       => $table['columns'] ?? [],
            'restUrl'       => esc_url_raw(rest_url('tablaswp/v1')),
            'nonce'         => wp_create_nonce('wp_rest'),
        ];

        $custom_css = isset($table['settings']['custom_css']) && is_string($table['settings']['custom_css'])
            ? wp_strip_all_tags($table['settings']['custom_css'])
            : '';

        ob_start();
        $template = locate_template('tablaswp/table-frontend.php');
        if ($template === '') {
            $template = TABLASWP_PATH . 'templates/table-frontend.php';
        }
        include $template;

        return (string) ob_get_clean();
    }
}
