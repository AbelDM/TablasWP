<?php
/**
 * Orquestador principal (Singleton) de TablasWP.
 *
 * Inicializa todos los servicios (Encryption, Updater, CRUD, Server-Side,
 * Shortcodes, Gráficos, TablasWP AI, Endpoint MCP y Addons modulares) en modo
 * abierto sin licencia y registra el panel de administración con ícono propio.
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
use TablasWP\AI\AiAssistantService;
use TablasWP\AI\McpEndpoint;
use TablasWP\Api\AiController;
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
    private AiAssistantService $ai_service;
    private McpEndpoint $mcp_endpoint;
    private AiController $ai_controller;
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
        $this->ai_service        = new AiAssistantService(
            $this->encryption,
            $this->license_manager,
            $this->tables,
            $this->rows,
            $this->charts
        );
        $this->mcp_endpoint      = new McpEndpoint(
            $this->encryption,
            $this->license_manager,
            $this->tables,
            $this->server_side,
            $this->charts
        );
        $this->ai_controller     = new AiController(
            $this->ai_service,
            $this->mcp_endpoint,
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
        add_action('rest_api_init', [$this->ai_controller, 'registerRoutes']);
        add_action(CacheManager::CRON_HOOK, [$this, 'handleCronCacheRefresh']);

        if (is_admin()) {
            add_action('admin_menu', [$this, 'registerAdminMenu']);
            add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
            add_action('admin_post_tablaswp_save_credentials', [$this, 'handleSaveCredentials']);
            add_action('admin_post_tablaswp_save_ai_mcp', [$this, 'handleSaveAiMcpSettings']);
            add_action('admin_post_tablaswp_toggle_addon', [$this, 'handleToggleAddon']);
        }
    }

    public function encryption(): Encryption
    {
        return $this->encryption;
    }

    public function license(): LicenseManager
    {
        return $this->license_manager;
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
            __('TablasWP AI', 'tablaswp'),
            __('TablasWP AI', 'tablaswp'),
            'manage_options',
            'tablaswp-ai',
            [$this, 'renderAiPage']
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
        wp_enqueue_script('tablaswp-admin', TABLASWP_URL . 'assets/admin/admin.js', [], TABLASWP_VERSION, true);

        if (str_contains($hook_suffix, 'tablaswp-charts')) {
            wp_enqueue_script('tablaswp-chart-engine-chartjs', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js', [], TABLASWP_VERSION, true);
            wp_enqueue_script('tablaswp-frontend-preview', TABLASWP_URL . 'assets/dist/frontend.js', ['tablaswp-chart-engine-chartjs'], TABLASWP_VERSION, true);
        }

        wp_localize_script('tablaswp-admin', 'TablasWPAdmin', [
            'restUrl'  => esc_url_raw(rest_url('tablaswp/v1')),
            'nonce'    => wp_create_nonce('wp_rest'),
            'adminUrl' => esc_url_raw(admin_url()),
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
     * Guarda credenciales externas cifrándolas con AES-256-CBC (nunca en texto plano).
     */
    public function handleSaveCredentials(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'tablaswp'), 403);
        }

        check_admin_referer('tablaswp_save_credentials_action', 'tablaswp_nonce');

        $existing = get_option('tablaswp_credentials', []);
        if (!is_array($existing)) {
            $existing = [];
        }

        $sensitive_fields = [
            'google_sheets_json',
            'airtable_api_key',
            'ai_api_key',
            'mcp_secret_token',
        ];

        foreach ($sensitive_fields as $field) {
            if (!isset($_POST[$field])) {
                continue;
            }

            $raw = wp_unslash((string) $_POST[$field]);
            $val = sanitize_textarea_field(trim($raw));

            if ($val !== '') {
                $existing[$field] = $this->encryption->encrypt($val);
            }
        }

        update_option('tablaswp_credentials', $existing, false);

        wp_safe_redirect(
            add_query_arg(
                ['page' => 'tablaswp-settings', 'updated' => 'credentials'],
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Guarda la configuración de proveedor IA (Gemini/OpenAI) y el interruptor del Endpoint MCP.
     */
    public function handleSaveAiMcpSettings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'tablaswp'), 403);
        }

        check_admin_referer('tablaswp_save_ai_mcp_action', 'tablaswp_nonce');

        $settings = get_option('tablaswp_settings', []);
        if (!is_array($settings)) {
            $settings = [];
        }

        $provider                = isset($_POST['ai_provider']) ? sanitize_key(wp_unslash((string) $_POST['ai_provider'])) : 'gemini';
        $settings['ai_provider'] = in_array($provider, ['gemini', 'openai'], true) ? $provider : 'gemini';
        $settings['mcp_enabled'] = !empty($_POST['mcp_enabled']);

        update_option('tablaswp_settings', $settings, false);

        wp_safe_redirect(
            add_query_arg(
                ['page' => 'tablaswp-settings', 'updated' => 'ai_mcp'],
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
     * Pantalla principal: Todas las Tablas (interfaz interactiva completa).
     */
    public function renderDashboardPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $this->renderAdminShell(__('TablasWP — Todas las Tablas', 'tablaswp'), 'tables');
    }

    /**
     * Pantalla: Constructor / Editor de Tablas (Fuentes, Columnas, Hoja de Cálculo y Skins).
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
        $this->renderAdminShell(__('TablasWP — Gráficos Dinámicos', 'tablaswp'), 'charts');
    }

    /**
     * Pantalla: Asistente TablasWP AI (Generar Tabla, SQL y Gráficos con borrador).
     */
    public function renderAiPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $this->renderAdminShell(__('TablasWP AI — Asistente Inteligente', 'tablaswp'), 'ai');
    }

    /**
     * Contenedor común para las pantallas SPA del administrador.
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
                        <span style="color:#64748b;font-size:12px;">TablasWP v<?php echo esc_html(TABLASWP_VERSION); ?> · <?php echo esc_html(TABLASWP_AUTHOR); ?></span>
                    </div>
                </div>
                <div>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tablaswp-editor')); ?>" class="button button-primary"><?php esc_html_e('+ Nueva Tabla', 'tablaswp'); ?></a>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tablaswp-charts')); ?>" class="button"><?php esc_html_e('Gráficos', 'tablaswp'); ?></a>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tablaswp-ai')); ?>" class="button"><?php esc_html_e('TablasWP AI', 'tablaswp'); ?></a>
                </div>
            </div>
            <div id="tablaswp-admin-app" data-screen="<?php echo esc_attr($screen); ?>"></div>
        </div>
        <?php
    }

    /**
     * Pantalla de Configuración, Bóveda de Credenciales Cifradas y Ajustes de IA/MCP.
     */
    public function renderSettingsPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $updated = isset($_GET['updated']) ? sanitize_key((string) $_GET['updated']) : '';
        if ($updated === 'credentials') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Credenciales cifradas (AES-256-CBC) y guardadas correctamente.', 'tablaswp') .
                '</p></div>';
        } elseif ($updated === 'ai_mcp') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración de TablasWP AI y Endpoint MCP guardada.', 'tablaswp') .
                '</p></div>';
        }

        $settings    = get_option('tablaswp_settings', []);
        $ai_provider = is_array($settings) ? (string) ($settings['ai_provider'] ?? 'gemini') : 'gemini';
        $mcp_enabled = is_array($settings) && !empty($settings['mcp_enabled']);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('TablasWP — Configuración', 'tablaswp'); ?></h1>

            <h2><?php esc_html_e('1. Bóveda de Credenciales Externas (AES-256-CBC)', 'tablaswp'); ?></h2>
            <p class="description">
                <?php esc_html_e('Por seguridad, las credenciales guardadas nunca se muestran nuevamente en texto plano. Deja un campo vacío para conservar su valor cifrado actual.', 'tablaswp'); ?>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="tablaswp_save_credentials" />
                <?php wp_nonce_field('tablaswp_save_credentials_action', 'tablaswp_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="twp_ai_api_key"><?php esc_html_e('API Key de IA (Gemini / OpenAI)', 'tablaswp'); ?></label></th>
                        <td><input type="password" id="twp_ai_api_key" name="ai_api_key" value="" class="regular-text" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="twp_airtable_api_key"><?php esc_html_e('Airtable API Token', 'tablaswp'); ?></label></th>
                        <td><input type="password" id="twp_airtable_api_key" name="airtable_api_key" value="" class="regular-text" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="twp_mcp_secret_token"><?php esc_html_e('Token Secreto Endpoint MCP', 'tablaswp'); ?></label></th>
                        <td><input type="password" id="twp_mcp_secret_token" name="mcp_secret_token" value="" class="regular-text" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="twp_google_sheets_json"><?php esc_html_e('Google Sheets Service Account / OAuth JSON', 'tablaswp'); ?></label></th>
                        <td><textarea id="twp_google_sheets_json" name="google_sheets_json" rows="4" class="large-text code" autocomplete="off"></textarea></td>
                    </tr>
                </table>
                <?php submit_button(__('Guardar Credenciales Cifradas', 'tablaswp')); ?>
            </form>

            <hr />

            <h2><?php esc_html_e('2. TablasWP AI y Endpoint MCP (Model Context Protocol)', 'tablaswp'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="tablaswp_save_ai_mcp" />
                <?php wp_nonce_field('tablaswp_save_ai_mcp_action', 'tablaswp_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="twp_ai_provider"><?php esc_html_e('Proveedor de IA', 'tablaswp'); ?></label></th>
                        <td>
                            <select id="twp_ai_provider" name="ai_provider">
                                <option value="gemini" <?php selected($ai_provider, 'gemini'); ?>>Google Gemini</option>
                                <option value="openai" <?php selected($ai_provider, 'openai'); ?>>OpenAI</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Endpoint MCP Externo', 'tablaswp'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="mcp_enabled" value="1" <?php checked($mcp_enabled); ?> />
                                <?php esc_html_e('Habilitar endpoint JSON-RPC 2.0 MCP para asistentes de IA externos', 'tablaswp'); ?>
                            </label>
                            <p class="description">
                                <?php echo esc_html__('Endpoint:', 'tablaswp'); ?>
                                <code><?php echo esc_html(rest_url('tablaswp/v1/mcp')); ?></code>
                            </p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('Guardar Ajustes de IA y MCP', 'tablaswp')); ?>
            </form>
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
        <div class="wrap">
            <h1><?php esc_html_e('TablasWP — Ecosistema de Addons', 'tablaswp'); ?></h1>
            <table class="widefat striped" style="margin-top: 16px;">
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
        <?php
    }

    /**
     * Pantalla "Acerca de / Soporte" con ícono y datos oficiales de Abel Daza y WhatsApp.
     */
    public function renderAboutPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Acerca de TablasWP / Soporte Técnico', 'tablaswp'); ?></h1>
            <div class="card" style="max-width: 680px; padding: 20px;">
                <div style="display:flex;align-items:center;gap:14px;margin-bottom:10px;">
                    <img src="<?php echo esc_url(TABLASWP_URL . 'assets/images/icon.svg'); ?>" alt="TablasWP" width="56" height="56" style="border-radius:12px;" />
                    <h2 style="margin:0;">TablasWP v<?php echo esc_html(TABLASWP_VERSION); ?></h2>
                </div>
                <p>
                    <?php esc_html_e('Plugin empresarial de tablas dinámicas, procesamiento Server-Side, gráficos interactivos, asistente de IA, endpoint MCP y Addons modulares para WordPress.', 'tablaswp'); ?>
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
