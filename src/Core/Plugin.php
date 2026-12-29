<?php
/**
 * Orquestador principal (Singleton) de TablasWP.
 *
 * Inicializa la capa de seguridad (Encryption, LicenseManager), el actualizador
 * de GitHub (Updater), internacionalización y las pantallas administrativas base
 * (Configuración/Licencia y Acerca de / Soporte).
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
            add_action('admin_post_tablaswp_save_credentials', [$this, 'handleSaveCredentials']);
            add_action('admin_post_tablaswp_save_ai_mcp', [$this, 'handleSaveAiMcpSettings']);
            add_action('admin_post_tablaswp_toggle_addon', [$this, 'handleToggleAddon']);
            add_action('admin_post_tablaswp_license_action', [$this, 'handleLicenseAction']);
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
     * Registra el menú principal de TablasWP en el panel de administración.
     */
    public function registerAdminMenu(): void
    {
        add_menu_page(
            __('TablasWP', 'tablaswp'),
            __('TablasWP', 'tablaswp'),
            'manage_options',
            'tablaswp',
            [$this, 'renderDashboardPage'],
            'dashicons-editor-table',
            30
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
            __('Configuración y Licencia', 'tablaswp'),
            __('Configuración y Licencia', 'tablaswp'),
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
            'license_api_url',
            'license_api_anon_key',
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
            $val = $field === 'license_api_url'
                ? esc_url_raw(trim($raw))
                : sanitize_textarea_field(trim($raw));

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
     * Procesa la activación, revalidación o desactivación de la licencia.
     */
    public function handleLicenseAction(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para realizar esta acción.', 'tablaswp'), 403);
        }

        check_admin_referer('tablaswp_license_action', 'tablaswp_nonce');

        $op = isset($_POST['license_op']) ? sanitize_key(wp_unslash((string) $_POST['license_op'])) : '';

        if ($op === 'activate') {
            $key    = isset($_POST['license_key']) ? sanitize_text_field(wp_unslash((string) $_POST['license_key'])) : '';
            $result = $this->license_manager->activate($key);
        } elseif ($op === 'deactivate') {
            $result = $this->license_manager->deactivate();
        } elseif ($op === 'revalidate') {
            $result = $this->license_manager->revalidate(true);
        } else {
            $result = [
                'success' => false,
                'status'  => 'invalid_action',
                'message' => __('Acción de licencia no válida.', 'tablaswp'),
            ];
        }

        set_transient('tablaswp_admin_flash_' . get_current_user_id(), $result, 60);

        wp_safe_redirect(admin_url('admin.php?page=tablaswp-settings'));
        exit;
    }

    /**
     * Pantalla principal (base preparada para Fase 2 y Fase 3).
     */
    public function renderDashboardPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $status = $this->license_manager->getStatus();
        if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'ai_mcp') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración de TablasWP AI y Endpoint MCP guardada.', 'tablaswp') .
                '</p></div>';
        }

        $settings    = get_option('tablaswp_settings', []);
        $ai_provider = is_array($settings) ? (string) ($settings['ai_provider'] ?? 'gemini') : 'gemini';
        $mcp_enabled = is_array($settings) && !empty($settings['mcp_enabled']);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('TablasWP — Panel Principal', 'tablaswp'); ?></h1>
            <p>
                <?php
                printf(
                    /* translators: %s: License status */
                    esc_html__('Estado de licencia: %s', 'tablaswp'),
                    '<strong>' . esc_html(strtoupper($status['status'])) . '</strong>'
                );
                if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'ai_mcp') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración de TablasWP AI y Endpoint MCP guardada.', 'tablaswp') .
                '</p></div>';
        }

        $settings    = get_option('tablaswp_settings', []);
        $ai_provider = is_array($settings) ? (string) ($settings['ai_provider'] ?? 'gemini') : 'gemini';
        $mcp_enabled = is_array($settings) && !empty($settings['mcp_enabled']);
        ?>
            </p>
            <p>
                <?php esc_html_e('Arquitectura núcleo inicializada (Fase 1). Los módulos CRUD, Server-Side, Gráficos, IA y Addons se integran en las siguientes fases.', 'tablaswp'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Pantalla de Licencia y Credenciales Externas (todos los campos vacíos por defecto).
     */
    public function renderSettingsPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $status = $this->license_manager->getStatus();
        $flash  = get_transient('tablaswp_admin_flash_' . get_current_user_id());
        if (is_array($flash)) {
            delete_transient('tablaswp_admin_flash_' . get_current_user_id());
            printf(
                '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                !empty($flash['success']) ? 'success' : 'error',
                esc_html((string) ($flash['message'] ?? ''))
            );
        }

        if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'credentials') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Credenciales cifradas (AES-256-CBC) y guardadas correctamente.', 'tablaswp') .
                '</p></div>';
        }
        if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'ai_mcp') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración de TablasWP AI y Endpoint MCP guardada.', 'tablaswp') .
                '</p></div>';
        }

        $settings    = get_option('tablaswp_settings', []);
        $ai_provider = is_array($settings) ? (string) ($settings['ai_provider'] ?? 'gemini') : 'gemini';
        $mcp_enabled = is_array($settings) && !empty($settings['mcp_enabled']);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('TablasWP — Configuración y Licencia', 'tablaswp'); ?></h1>

            <h2><?php esc_html_e('1. Activación de Licencia por Dominio', 'tablaswp'); ?></h2>
            <p>
                <?php
                printf(
                    /* translators: 1: Normalized domain, 2: License status */
                    esc_html__('Dominio vinculado: %1$s | Estado actual: %2$s', 'tablaswp'),
                    '<code>' . esc_html($status['domain']) . '</code>',
                    '<strong>' . esc_html(strtoupper($status['status'])) . '</strong>'
                );
                if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'ai_mcp') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración de TablasWP AI y Endpoint MCP guardada.', 'tablaswp') .
                '</p></div>';
        }

        $settings    = get_option('tablaswp_settings', []);
        $ai_provider = is_array($settings) ? (string) ($settings['ai_provider'] ?? 'gemini') : 'gemini';
        $mcp_enabled = is_array($settings) && !empty($settings['mcp_enabled']);
        ?>
            </p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="tablaswp_license_action" />
                <?php wp_nonce_field('tablaswp_license_action', 'tablaswp_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="twp_license_key"><?php esc_html_e('Clave de Licencia', 'tablaswp'); ?></label></th>
                        <td>
                            <input type="password" id="twp_license_key" name="license_key" value="" class="regular-text" autocomplete="off" placeholder="<?php esc_attr_e('Ingresa tu clave de licencia', 'tablaswp'); ?>" />
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <button type="submit" name="license_op" value="activate" class="button button-primary"><?php esc_html_e('Activar Licencia', 'tablaswp'); ?></button>
                    <button type="submit" name="license_op" value="revalidate" class="button"><?php esc_html_e('Revalidar Ahora', 'tablaswp'); ?></button>
                    <button type="submit" name="license_op" value="deactivate" class="button"><?php esc_html_e('Desactivar en este Dominio', 'tablaswp'); ?></button>
                </p>
            </form>

            <hr />

            <h2><?php esc_html_e('2. Bóveda de Credenciales Externas (AES-256-CBC)', 'tablaswp'); ?></h2>
            <p class="description">
                <?php esc_html_e('Por seguridad, las credenciales guardadas nunca se muestran nuevamente en texto plano. Deja un campo vacío para conservar su valor cifrado actual.', 'tablaswp'); ?>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="tablaswp_save_credentials" />
                <?php wp_nonce_field('tablaswp_save_credentials_action', 'tablaswp_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="twp_license_api_url"><?php esc_html_e('URL Servidor de Licencias (Supabase / REST)', 'tablaswp'); ?></label></th>
                        <td><input type="url" id="twp_license_api_url" name="license_api_url" value="" class="regular-text" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="twp_license_api_anon_key"><?php esc_html_e('Supabase Anon Key / API Token', 'tablaswp'); ?></label></th>
                        <td><input type="password" id="twp_license_api_anon_key" name="license_api_anon_key" value="" class="regular-text" autocomplete="off" /></td>
                    </tr>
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

            <h2><?php esc_html_e('3. TablasWP AI y Endpoint MCP (Model Context Protocol)', 'tablaswp'); ?></h2>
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
                ['page' => 'tablaswp-addons', 'status' => $ok ? 'updated' : 'blocked'],
                admin_url('admin.php')
            )
        );
        exit;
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
        } elseif ($status_param === 'blocked') {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Activa una licencia válida para habilitar este Addon.', 'tablaswp') . '</p></div>';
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
                        <th><?php esc_html_e('Licencia / Flag', 'tablaswp'); ?></th>
                        <th><?php esc_html_e('Acción', 'tablaswp'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($addons as $addon) : ?>
                        <tr>
                            <td><strong><?php echo esc_html((string) $addon['name']); ?></strong></td>
                            <td><?php echo esc_html((string) $addon['description']); ?></td>
                            <td>
                                <code><?php echo esc_html((string) $addon['feature_flag']); ?></code><br />
                                <?php echo !empty($addon['licensed']) ? '<span style="color:#059669;">' . esc_html__('Autorizado', 'tablaswp') . '</span>' : '<span style="color:#dc2626;">' . esc_html__('Requiere licencia', 'tablaswp') . '</span>'; ?>
                            </td>
                            <td>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <input type="hidden" name="action" value="tablaswp_toggle_addon" />
                                    <?php wp_nonce_field('tablaswp_toggle_addon_action', 'tablaswp_nonce'); ?>
                                    <input type="hidden" name="addon_slug" value="<?php echo esc_attr((string) $addon['slug']); ?>" />
                                    <input type="hidden" name="addon_enable" value="<?php echo !empty($addon['enabled']) ? '0' : '1'; ?>" />
                                    <button type="submit" class="button <?php echo !empty($addon['enabled']) ? '' : 'button-primary'; ?>" <?php disabled(empty($addon['licensed']) && empty($addon['enabled'])); ?>>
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
     * Pantalla "Acerca de / Soporte" con datos oficiales de Abel Daza y WhatsApp.
     */
    public function renderAboutPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'ai_mcp') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración de TablasWP AI y Endpoint MCP guardada.', 'tablaswp') .
                '</p></div>';
        }

        $settings    = get_option('tablaswp_settings', []);
        $ai_provider = is_array($settings) ? (string) ($settings['ai_provider'] ?? 'gemini') : 'gemini';
        $mcp_enabled = is_array($settings) && !empty($settings['mcp_enabled']);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Acerca de TablasWP / Soporte Técnico', 'tablaswp'); ?></h1>
            <div class="card" style="max-width: 680px; padding: 20px;">
                <h2>TablasWP v<?php echo esc_html(TABLASWP_VERSION); ?></h2>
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
                                    if (isset($_GET['updated']) && sanitize_key((string) $_GET['updated']) === 'ai_mcp') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Configuración de TablasWP AI y Endpoint MCP guardada.', 'tablaswp') .
                '</p></div>';
        }

        $settings    = get_option('tablaswp_settings', []);
        $ai_provider = is_array($settings) ? (string) ($settings['ai_provider'] ?? 'gemini') : 'gemini';
        $mcp_enabled = is_array($settings) && !empty($settings['mcp_enabled']);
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
