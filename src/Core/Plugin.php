<?php
/**
 * Orquestador principal (Singleton) de TablasWP.
 *
 * Gestiona tablas dinámicas, importación/exportación CSV/TXT/JSON/Excel,
 * procesamiento Server-Side, gráficos multi-motor, Addons modulares,
 * configuración general y búsqueda manual/automática de actualizaciones.
 *
 * @package TablasWP\Core
 */

declare(strict_types=1);

namespace TablasWP\Core;

use TablasWP\Addons\AddonManager;
use TablasWP\Addons\Airtable\AirtableAddon;
use TablasWP\Addons\FormBridges\FormBridgesAddon;
use TablasWP\Addons\MasterDetail\MasterDetailAddon;
use TablasWP\Addons\PowerfulFilters\PowerfulFiltersAddon;
use TablasWP\Addons\ReportBuilder\ReportBuilderAddon;
use TablasWP\Api\ChartsController;
use TablasWP\Api\TablesController;
use TablasWP\Charts\ChartDataTransformer;
use TablasWP\Charts\ChartRenderer;
use TablasWP\Charts\ChartRepository;
use TablasWP\DataSources\DataSourceFactory;
use TablasWP\Security\Encryption;
use TablasWP\Security\LicenseManager;
use TablasWP\Tables\CacheManager;
use TablasWP\Tables\FormulaEngine;
use TablasWP\Tables\RowRepository;
use TablasWP\Tables\ServerSideProcessor;
use TablasWP\Tables\ShortcodeRenderer;
use TablasWP\Tables\TableRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class Plugin
{
    private static ?self $instance = null;

    private Encryption $encryption;
    private LicenseManager $license_manager;
    private Updater $updater;
    private TableRepository $tables;
    private RowRepository $rows;
    private CacheManager $cache;
    private DataSourceFactory $sources;
    private FormulaEngine $formulas;
    private ServerSideProcessor $server_side;
    private ShortcodeRenderer $shortcode;
    private ChartRepository $charts;
    private ChartDataTransformer $chart_transformer;
    private ChartRenderer $chart_renderer;
    private TablesController $tables_controller;
    private ChartsController $charts_controller;
    private AddonManager $addons;
    private bool $initialized = false;

    private function __construct()
    {
        $this->encryption        = new Encryption();
        $this->license_manager   = new LicenseManager($this->encryption);
        $this->updater           = new Updater($this->license_manager);
        $this->tables            = new TableRepository();
        $this->rows              = new RowRepository();
        $this->cache             = new CacheManager();
        $this->sources           = new DataSourceFactory($this->license_manager, $this->encryption, $this->rows);
        $this->formulas          = new FormulaEngine();
        $this->server_side       = new ServerSideProcessor(
            $this->sources,
            $this->rows,
            $this->formulas,
            $this->cache,
            $this->license_manager
        );
        $this->shortcode         = new ShortcodeRenderer($this->tables, $this->rows, $this->license_manager);
        $this->charts            = new ChartRepository();
        $this->chart_transformer = new ChartDataTransformer();
        $this->chart_renderer    = new ChartRenderer($this->charts, $this->tables, $this->rows, $this->license_manager);
        $this->tables_controller = new TablesController(
            $this->tables,
            $this->rows,
            $this->cache,
            $this->sources,
            $this->license_manager,
            $this->server_side
        );
        $this->charts_controller = new ChartsController(
            $this->charts,
            $this->chart_transformer,
            $this->tables,
            $this->rows,
            $this->server_side,
            $this->license_manager
        );
        $this->addons            = new AddonManager($this->license_manager);
        $this->addons->register(new MasterDetailAddon($this->tables, $this->rows));
        $this->addons->register(new PowerfulFiltersAddon($this->tables, $this->rows, $this->server_side));
        $this->addons->register(new ReportBuilderAddon($this->tables, $this->rows, $this->server_side));
        $this->addons->register(new FormBridgesAddon($this->sources));
        $this->addons->register(new AirtableAddon($this->sources, $this->encryption));
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Arranca los servicios principales del plugin.
     */
    public function init(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        add_action('init', [$this, 'loadTextdomain']);

        $this->license_manager->registerHooks();
        $this->updater->registerHooks();
        $this->shortcode->register();
        $this->chart_renderer->register();
        $this->addons->bootEnabledAddons();

        add_action('rest_api_init', [$this->tables_controller, 'registerRoutes']);
        add_action('rest_api_init', [$this->charts_controller, 'registerRoutes']);
        add_action(CacheManager::CRON_HOOK, [$this, 'handleCronCacheRefresh']);

        if (is_admin()) {
            add_action('admin_menu', [$this, 'registerAdminMenu']);
            add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
            add_action('admin_notices', [$this, 'renderUpdateCheckNotice']);
            add_action('admin_post_tablaswp_save_settings', [$this, 'handleSaveSettings']);
            add_action('admin_post_tablaswp_toggle_addon', [$this, 'handleToggleAddon']);
            add_action('admin_post_tablaswp_check_updates', [$this, 'handleCheckUpdates']);
        }
    }

    public function encryption(): Encryption
    {
        return $this->encryption;
    }

    public function updater(): Updater
    {
        return $this->updater;
    }

    public function tables(): TableRepository
    {
        return $this->tables;
    }

    public function rows(): RowRepository
    {
        return $this->rows;
    }

    public function cache(): CacheManager
    {
        return $this->cache;
    }

    public function sources(): DataSourceFactory
    {
        return $this->sources;
    }

    /**
     * Refresca la caché de una tabla programada vía WP-Cron.
     */
    public function handleCronCacheRefresh(int $table_id): void
    {
        $table = $this->tables->find($table_id);
        if ($table === null) {
            $this->cache->scheduleRefresh($table_id, 0);
            return;
        }

        $this->cache->invalidate($table_id);

        try {
            $connector = $this->sources->make((string) $table['table_type']);
            $payload   = $connector->fetch(
                is_array($table['source_config']) ? $table['source_config'] : [],
                ['table' => $table]
            );
            if ((int) $table['cache_ttl'] > 0) {
                $this->cache->set($table_id, $payload, (int) $table['cache_ttl'], 'rows');
            }
        } catch (\Throwable) {
            // Fallo silencioso en ejecución background de WP-Cron.
        }
    }

    /**
     * Carga archivos de traducción del plugin.
     */
    public function loadTextdomain(): void
    {
        load_plugin_textdomain(
            'tablaswp',
            false,
            dirname(TABLASWP_BASENAME) . '/languages'
        );
    }

    /**
     * Registra el menú principal de TablasWP con ícono SVG propio.
     */
    public function registerAdminMenu(): void
    {
        add_menu_page(
            __('TablasWP', 'tablaswp'),
            __('TablasWP', 'tablaswp'),
            'manage_options',
            'tablaswp',
            [$this, 'renderDashboardPage'],
            $this->getAdminMenuIcon(),
            30
        );

        add_submenu_page(
            'tablaswp',
            __('Todas las Tablas', 'tablaswp'),
            __('Todas las Tablas', 'tablaswp'),
            'manage_options',
            'tablaswp',
            [$this, 'renderDashboardPage']
        );

        add_submenu_page(
            'tablaswp',
            __('Crear / Editar Tabla', 'tablaswp'),
            __('Crear Tabla', 'tablaswp'),
            'manage_options',
            'tablaswp-editor',
            [$this, 'renderEditorPage']
        );

        add_submenu_page(
            'tablaswp',
            __('Gráficos (Charts)', 'tablaswp'),
            __('Gráficos', 'tablaswp'),
            'manage_options',
            'tablaswp-charts',
            [$this, 'renderChartsPage']
        );

        add_submenu_page(
            'tablaswp',
            __('Addons Modulares', 'tablaswp'),
            __('Addons', 'tablaswp'),
            'manage_options',
            'tablaswp-addons',
            [$this, 'renderAddonsPage']
        );

        add_submenu_page(
            'tablaswp',
            __('Configuración', 'tablaswp'),
            __('Configuración', 'tablaswp'),
            'manage_options',
            'tablaswp-settings',
            [$this, 'renderSettingsPage']
        );

        add_submenu_page(
            'tablaswp',
            __('Acerca de / Soporte', 'tablaswp'),
            __('Acerca de / Soporte', 'tablaswp'),
            'manage_options',
            'tablaswp-about',
            [$this, 'renderAboutPage']
        );
    }

    /**
     * Encola los estilos y scripts del constructor visual en las pantallas de TablasWP.
     */
    public function enqueueAdminAssets(string $hook_suffix): void
    {
        if (!str_contains($hook_suffix, 'tablaswp')) {
            return;
        }

        wp_enqueue_style('tablaswp-admin', TABLASWP_URL . 'assets/admin/admin.css', [], TABLASWP_VERSION);
        wp_enqueue_style('tablaswp-skins-preview', TABLASWP_URL . 'assets/src/skins.css', [], TABLASWP_VERSION);
        wp_enqueue_script('tablaswp-admin', TABLASWP_URL . 'assets/admin/admin.js', [], TABLASWP_VERSION, true);

        if (str_contains($hook_suffix, 'tablaswp-charts') || str_contains($hook_suffix, 'tablaswp-editor')) {
            wp_enqueue_script('tablaswp-chart-engine-chartjs', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js', [], TABLASWP_VERSION, true);
            wp_enqueue_script('tablaswp-frontend-preview', TABLASWP_URL . 'assets/dist/frontend.js', ['tablaswp-chart-engine-chartjs'], TABLASWP_VERSION, true);
        }

        $settings = get_option('tablaswp_settings', []);
        wp_localize_script('tablaswp-admin', 'TablasWPAdmin', [
            'restUrl'         => esc_url_raw(rest_url('tablaswp/v1')),
            'nonce'           => wp_create_nonce('wp_rest'),
            'adminUrl'        => esc_url_raw(admin_url()),
            'defaultSkin'     => is_array($settings) ? (string) ($settings['default_skin'] ?? 'material') : 'material',
            'defaultPerPage'  => is_array($settings) ? (int) ($settings['rows_per_page'] ?? 25) : 25,
        ]);
    }

    /**
     * Devuelve el ícono SVG del menú de administración de WordPress en base64.
     */
    private function getAdminMenuIcon(): string
    {
        $icon_path = TABLASWP_PATH . 'assets/images/menu-icon.svg';
        if (is_readable($icon_path)) {
            $svg = file_get_contents($icon_path);
            if (is_string($svg) && $svg !== '') {
                return 'data:image/svg+xml;base64,' . base64_encode($svg);
            }
        }

        return 'dashicons-editor-table';
    }

    /**
     * Genera la URL firmada con Nonce para el botón "Buscar actualizaciones".
     */
    public function getCheckUpdatesUrl(string $redirect = 'settings'): string
    {
        return wp_nonce_url(
            admin_url('admin-post.php?action=tablaswp_check_updates&redirect=' . sanitize_key($redirect)),
            'tablaswp_check_updates_action',
            'tablaswp_nonce'
        );
    }

    /**
     * Ejecuta la comprobación manual de actualizaciones desde GitHub.
     */
    public function handleCheckUpdates(): void
    {
        if (!current_user_can('update_plugins') && !current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para buscar actualizaciones.', 'tablaswp'), 403);
        }

        check_admin_referer('tablaswp_check_updates_action', 'tablaswp_nonce');

        $result = $this->updater->forceCheck();
        set_transient('tablaswp_update_check_notice_' . get_current_user_id(), $result, 60);

        $redirect = isset($_REQUEST['redirect']) ? sanitize_key((string) $_REQUEST['redirect']) : 'settings';
        $target   = match ($redirect) {
            'plugins' => admin_url('plugins.php'),
            'about'   => admin_url('admin.php?page=tablaswp-about'),
            'tables'  => admin_url('admin.php?page=tablaswp'),
            default   => admin_url('admin.php?page=tablaswp-settings'),
        };

        wp_safe_redirect($target);
        exit;
    }

    /**
     * Muestra el resultado de la búsqueda manual de actualizaciones.
     */
    public function renderUpdateCheckNotice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $key    = 'tablaswp_update_check_notice_' . get_current_user_id();
        $result = get_transient($key);
        if (!is_array($result)) {
            return;
        }

        delete_transient($key);

        $class = !empty($result['has_update']) ? 'notice-info' : 'notice-success';
        $extra = !empty($result['has_update'])
            ? sprintf(
                ' <a href="%s" class="button button-primary button-small" style="margin-left:8px;">%s</a>',
                esc_url(admin_url('plugins.php')),
                esc_html__('Ir a Plugins para actualizar', 'tablaswp')
            )
            : '';

        printf(
            '<div class="notice %s is-dismissible"><p><strong>TablasWP:</strong> %s%s</p></div>',
            esc_attr($class),
            esc_html((string) ($result['message'] ?? '')),
            $extra // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above with esc_url/esc_html.
        );
    }

    /**
     * Guarda los ajustes generales de TablasWP.
     */
    public function handleSaveSettings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'tablaswp'), 403);
        }

        check_admin_referer('tablaswp_save_settings_action', 'tablaswp_nonce');

        $settings = get_option('tablaswp_settings', []);
        if (!is_array($settings)) {
            $settings = [];
        }

        $skin = isset($_POST['default_skin']) ? sanitize_key(wp_unslash((string) $_POST['default_skin'])) : 'material';
        if (!in_array($skin, ShortcodeRenderer::AVAILABLE_SKINS, true)) {
            $skin = 'material';
        }

        $settings['default_skin']   = $skin;
        $settings['rows_per_page']  = min(200, max(5, (int) ($_POST['rows_per_page'] ?? 25)));
        $settings['date_format']    = sanitize_text_field(wp_unslash((string) ($_POST['date_format'] ?? 'Y-m-d')));
        $settings['number_format']  = sanitize_text_field(wp_unslash((string) ($_POST['number_format'] ?? '1,000.00')));
        $settings['decimal_places'] = min(6, max(0, (int) ($_POST['decimal_places'] ?? 2)));

        update_option('tablaswp_settings', $settings, false);

        wp_safe_redirect(
            add_query_arg(
                ['page' => 'tablaswp-settings', 'updated' => 'general'],
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Activa o desactiva un Addon modular desde el panel de administración.
     */
    public function handleToggleAddon(): void
    {
        if (!current_user_can('manage_options') && !current_user_can('tablaswp_manage_addons')) {
            wp_die(esc_html__('No tienes permisos para gestionar Addons.', 'tablaswp'), 403);
        }

        check_admin_referer('tablaswp_toggle_addon_action', 'tablaswp_nonce');

        $slug    = isset($_POST['addon_slug']) ? sanitize_key(wp_unslash((string) $_POST['addon_slug'])) : '';
        $enabled = !empty($_POST['addon_enable']);
        $ok      = $this->addons->setEnabled($slug, $enabled);

        wp_safe_redirect(
            add_query_arg(
                ['page' => 'tablaswp-addons', 'status' => $ok ? 'updated' : 'error'],
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Pantalla principal: Todas las Tablas.
     */
    public function renderDashboardPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $this->renderAdminShell(__('TablasWP — Todas las Tablas', 'tablaswp'), 'tables');
    }

    /**
     * Pantalla: Constructor / Editor de Tablas.
     */
    public function renderEditorPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $this->renderAdminShell(__('TablasWP — Constructor de Tablas', 'tablaswp'), 'editor');
    }

    /**
     * Pantalla: Constructor y Listado de Gráficos (Charts).
     */
    public function renderChartsPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $this->renderAdminShell(__('TablasWP — Constructor de Gráficos', 'tablaswp'), 'charts');
    }

    /**
     * Contenedor moderno común para las pantallas SPA del administrador.
     */
    private function renderAdminShell(string $heading, string $screen): void
    {
        ?>
        <div class="wrap twp-admin-wrap">
            <div class="twp-admin-header">
                <div class="twp-admin-brand">
                    <img src="<?php echo esc_url(TABLASWP_URL . 'assets/images/icon.svg'); ?>" alt="TablasWP" />
                    <div>
                        <h1><?php echo esc_html($heading); ?></h1>
                        <span class="twp-admin-subtitle">TablasWP v<?php echo esc_html(TABLASWP_VERSION); ?> · <?php echo esc_html(TABLASWP_AUTHOR); ?></span>
                    </div>
                </div>
                <div class="twp-admin-header-actions">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tablaswp-editor')); ?>" class="twp-btn-modern twp-btn-modern-primary"><?php esc_html_e('+ Nueva Tabla', 'tablaswp'); ?></a>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tablaswp-charts')); ?>" class="twp-btn-modern"><?php esc_html_e('Gráficos', 'tablaswp'); ?></a>
                    <a href="<?php echo esc_url($this->getCheckUpdatesUrl('tables')); ?>" class="twp-btn-modern"><?php esc_html_e('Buscar actualizaciones', 'tablaswp'); ?></a>
                </div>
            </div>
            <div id="tablaswp-admin-app" data-screen="<?php echo esc_attr($screen); ?>"></div>
        </div>
        <?php
    }

    /**
     * Pantalla de Configuración General y Actualizaciones.
     */
    public function renderSettingsPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'general') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración general guardada correctamente.', 'tablaswp') .
                '</p></div>';
        }

        $settings       = get_option('tablaswp_settings', []);
        $default_skin   = is_array($settings) ? (string) ($settings['default_skin'] ?? 'material') : 'material';
        $rows_per_page  = is_array($settings) ? (int) ($settings['rows_per_page'] ?? 25) : 25;
        $date_format    = is_array($settings) ? (string) ($settings['date_format'] ?? 'Y-m-d') : 'Y-m-d';
        $number_format  = is_array($settings) ? (string) ($settings['number_format'] ?? '1,000.00') : '1,000.00';
        $decimal_places = is_array($settings) ? (int) ($settings['decimal_places'] ?? 2) : 2;
        ?>
        <div class="wrap twp-admin-wrap">
            <div class="twp-admin-header">
                <div class="twp-admin-brand">
                    <img src="<?php echo esc_url(TABLASWP_URL . 'assets/images/icon.svg'); ?>" alt="TablasWP" />
                    <div>
                        <h1><?php esc_html_e('TablasWP — Configuración General', 'tablaswp'); ?></h1>
                        <span class="twp-admin-subtitle"><?php esc_html_e('Apariencia predeterminada, formatos y actualizaciones', 'tablaswp'); ?></span>
                    </div>
                </div>
                <div class="twp-admin-header-actions">
                    <a href="<?php echo esc_url($this->getCheckUpdatesUrl('settings')); ?>" class="twp-btn-modern twp-btn-modern-primary"><?php esc_html_e('Buscar actualizaciones ahora', 'tablaswp'); ?></a>
                </div>
            </div>

            <div class="twp-admin-card">
                <h2 style="margin-top:0;"><?php esc_html_e('Preferencias Predeterminadas de Tablas', 'tablaswp'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="tablaswp_save_settings" />
                    <?php wp_nonce_field('tablaswp_save_settings_action', 'tablaswp_nonce'); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="twp_default_skin"><?php esc_html_e('Skin Predeterminado', 'tablaswp'); ?></label></th>
                            <td>
                                <select id="twp_default_skin" name="default_skin">
                                    <?php foreach (ShortcodeRenderer::AVAILABLE_SKINS as $skin) : ?>
                                        <option value="<?php echo esc_attr($skin); ?>" <?php selected($default_skin, $skin); ?>>
                                            <?php echo esc_html(ucfirst($skin)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="twp_rows_per_page"><?php esc_html_e('Filas por página por defecto', 'tablaswp'); ?></label></th>
                            <td>
                                <select id="twp_rows_per_page" name="rows_per_page">
                                    <?php foreach ([10, 25, 50, 100] as $size) : ?>
                                        <option value="<?php echo esc_attr((string) $size); ?>" <?php selected($rows_per_page, $size); ?>>
                                            <?php echo esc_html((string) $size); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="twp_date_format"><?php esc_html_e('Formato de fecha', 'tablaswp'); ?></label></th>
                            <td>
                                <select id="twp_date_format" name="date_format">
                                    <option value="Y-m-d" <?php selected($date_format, 'Y-m-d'); ?>>YYYY-MM-DD (2026-12-28)</option>
                                    <option value="d/m/Y" <?php selected($date_format, 'd/m/Y'); ?>>DD/MM/YYYY (28/12/2026)</option>
                                    <option value="m/d/Y" <?php selected($date_format, 'm/d/Y'); ?>>MM/DD/YYYY (12/28/2026)</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="twp_number_format"><?php esc_html_e('Formato numérico', 'tablaswp'); ?></label></th>
                            <td>
                                <select id="twp_number_format" name="number_format">
                                    <option value="1,000.00" <?php selected($number_format, '1,000.00'); ?>>1,000.00</option>
                                    <option value="1.000,00" <?php selected($number_format, '1.000,00'); ?>>1.000,00</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="twp_decimal_places"><?php esc_html_e('Decimales por defecto', 'tablaswp'); ?></label></th>
                            <td><input type="number" id="twp_decimal_places" name="decimal_places" min="0" max="6" value="<?php echo esc_attr((string) $decimal_places); ?>" class="small-text" /></td>
                        </tr>
                    </table>
                    <?php submit_button(__('Guardar Configuración', 'tablaswp')); ?>
                </form>
            </div>

            <div class="twp-admin-card">
                <h2 style="margin-top:0;"><?php esc_html_e('Actualizaciones Automáticas', 'tablaswp'); ?></h2>
                <p>
                    <?php
                    printf(
                        /* translators: %s: Current plugin version */
                        esc_html__('Versión instalada: %s · Conectado a GitHub (AbelDM/wp-plugins-updates/tablaswp/info.json).', 'tablaswp'),
                        '<strong>v' . esc_html(TABLASWP_VERSION) . '</strong>'
                    );
                    ?>
                </p>
                <a href="<?php echo esc_url($this->getCheckUpdatesUrl('settings')); ?>" class="button button-primary">
                    <?php esc_html_e('Buscar actualizaciones ahora', 'tablaswp'); ?>
                </a>
            </div>
        </div>
        <?php
    }

    /**
     * Pantalla de gestión de Addons activables/desactivables.
     */
    public function renderAddonsPage(): void
    {
        if (!current_user_can('manage_options') && !current_user_can('tablaswp_manage_addons')) {
            return;
        }

        $status_param = isset($_GET['status']) ? sanitize_key((string) $_GET['status']) : '';
        if ($status_param === 'updated') {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Estado del Addon actualizado correctamente.', 'tablaswp') . '</p></div>';
        }

        $addons = $this->addons->listAll();
        ?>
        <div class="wrap twp-admin-wrap">
            <div class="twp-admin-header">
                <div class="twp-admin-brand">
                    <img src="<?php echo esc_url(TABLASWP_URL . 'assets/images/icon.svg'); ?>" alt="TablasWP" />
                    <div>
                        <h1><?php esc_html_e('TablasWP — Ecosistema de Addons', 'tablaswp'); ?></h1>
                        <span class="twp-admin-subtitle"><?php esc_html_e('Activa o desactiva módulos adicionales según tus necesidades', 'tablaswp'); ?></span>
                    </div>
                </div>
            </div>
            <div class="twp-admin-card">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Addon', 'tablaswp'); ?></th>
                            <th><?php esc_html_e('Descripción', 'tablaswp'); ?></th>
                            <th><?php esc_html_e('Estado', 'tablaswp'); ?></th>
                            <th><?php esc_html_e('Acción', 'tablaswp'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($addons as $addon) : ?>
                            <tr>
                                <td><strong><?php echo esc_html((string) $addon['name']); ?></strong></td>
                                <td><?php echo esc_html((string) $addon['description']); ?></td>
                                <td>
                                    <?php if (!empty($addon['enabled'])) : ?>
                                        <span style="color:#059669;font-weight:600;"><?php esc_html_e('Activo', 'tablaswp'); ?></span>
                                    <?php else : ?>
                                        <span style="color:#64748b;"><?php esc_html_e('Inactivo', 'tablaswp'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                        <input type="hidden" name="action" value="tablaswp_toggle_addon" />
                                        <?php wp_nonce_field('tablaswp_toggle_addon_action', 'tablaswp_nonce'); ?>
                                        <input type="hidden" name="addon_slug" value="<?php echo esc_attr((string) $addon['slug']); ?>" />
                                        <input type="hidden" name="addon_enable" value="<?php echo !empty($addon['enabled']) ? '0' : '1'; ?>" />
                                        <button type="submit" class="button <?php echo !empty($addon['enabled']) ? '' : 'button-primary'; ?>">
                                            <?php echo !empty($addon['enabled']) ? esc_html__('Desactivar', 'tablaswp') : esc_html__('Activar', 'tablaswp'); ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }

    /**
     * Pantalla "Acerca de / Soporte" con ícono, buscar actualizaciones y WhatsApp de Abel Daza.
     */
    public function renderAboutPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap twp-admin-wrap">
            <div class="twp-admin-header">
                <div class="twp-admin-brand">
                    <img src="<?php echo esc_url(TABLASWP_URL . 'assets/images/icon.svg'); ?>" alt="TablasWP" />
                    <div>
                        <h1><?php esc_html_e('Acerca de TablasWP / Soporte Técnico', 'tablaswp'); ?></h1>
                        <span class="twp-admin-subtitle">TablasWP v<?php echo esc_html(TABLASWP_VERSION); ?></span>
                    </div>
                </div>
                <div class="twp-admin-header-actions">
                    <a href="<?php echo esc_url($this->getCheckUpdatesUrl('about')); ?>" class="twp-btn-modern twp-btn-modern-primary"><?php esc_html_e('Buscar actualizaciones', 'tablaswp'); ?></a>
                </div>
            </div>

            <div class="twp-admin-card" style="max-width: 720px;">
                <p>
                    <?php esc_html_e('Plugin moderno de tablas dinámicas, importación/exportación CSV/TXT/JSON/Excel, procesamiento Server-Side, gráficos interactivos multi-motor y Addons modulares para WordPress.', 'tablaswp'); ?>
                </p>
                <table class="widefat striped" style="margin-top: 16px;">
                    <tbody>
                        <tr>
                            <th><?php esc_html_e('Autor', 'tablaswp'); ?></th>
                            <td><?php echo esc_html(TABLASWP_AUTHOR); ?></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Soporte Técnico / WhatsApp', 'tablaswp'); ?></th>
                            <td>
                                <a href="<?php echo esc_url(TABLASWP_SUPPORT_WHATSAPP); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary">
                                    <?php
                                    printf(
                                        /* translators: %s: Support phone number */
                                        esc_html__('Contactar por WhatsApp (%s)', 'tablaswp'),
                                        esc_html(TABLASWP_SUPPORT_PHONE)
                                    );
                                    ?>
                                </a>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Repositorio de Actualizaciones', 'tablaswp'); ?></th>
                            <td><code>AbelDM/wp-plugins-updates/tablaswp/info.json</code></td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e('Requisitos', 'tablaswp'); ?></th>
                            <td>PHP <?php echo esc_html(TABLASWP_MIN_PHP); ?>+ / WordPress <?php echo esc_html(TABLASWP_MIN_WP); ?>+</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }
}
