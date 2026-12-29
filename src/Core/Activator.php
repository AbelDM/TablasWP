<?php
/**
 * Activador del plugin TablasWP.
 *
 * Crea el esquema de base de datos vacío mediante dbDelta(), registra capacidades
 * granulares RBAC, inicializa opciones vacías (cero hardcoding) y programa WP-Cron.
 *
 * @package TablasWP\Core
 */

declare(strict_types=1);

namespace TablasWP\Core;

use TablasWP\Security\LicenseManager;

if (!defined('ABSPATH')) {
    exit;
}

final class Activator
{
    /**
     * Capacidades granulares del plugin para control de acceso (RBAC).
     *
     * @var string[]
     */
    public const CAPABILITIES = [
        'tablaswp_manage_settings',
        'tablaswp_create_tables',
        'tablaswp_edit_tables',
        'tablaswp_delete_tables',
        'tablaswp_edit_rows',
        'tablaswp_manage_charts',
        'tablaswp_use_ai',
        'tablaswp_manage_addons',
    ];

    /**
     * Ejecuta la activación del plugin (sitio único o red multisitio).
     */
    public static function activate(bool $network_wide = false): void
    {
        if (is_multisite() && $network_wide) {
            $site_ids = get_sites(['fields' => 'ids']);
            foreach ($site_ids as $site_id) {
                switch_to_blog((int) $site_id);
                self::activateSingleSite();
                restore_current_blog();
            }
            return;
        }

        self::activateSingleSite();
    }

    /**
     * Activa TablasWP en el sitio actual.
     */
    private static function activateSingleSite(): void
    {
        self::createTables();
        self::registerCapabilities();
        self::initializeDefaultOptions();
        self::scheduleCronEvents();

        update_option('tablaswp_db_version', TABLASWP_DB_VERSION, false);
        update_option('tablaswp_version', TABLASWP_VERSION, false);

        flush_rewrite_rules();
    }

    /**
     * Crea las 4 tablas principales completamente vacías (sin datos semilla).
     */
    public static function createTables(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();

        $tables_table  = $wpdb->prefix . 'tablaswp_tables';
        $columns_table = $wpdb->prefix . 'tablaswp_columns';
        $charts_table  = $wpdb->prefix . 'tablaswp_charts';
        $rows_table    = $wpdb->prefix . 'tablaswp_rows';

        $sql_tables = "CREATE TABLE {$tables_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            uuid char(36) NOT NULL,
            title varchar(255) NOT NULL,
            slug varchar(191) NOT NULL,
            table_type varchar(50) NOT NULL DEFAULT 'simple',
            source_config longtext DEFAULT NULL,
            mysql_table_name varchar(191) DEFAULT NULL,
            server_side tinyint(1) NOT NULL DEFAULT 0,
            editable tinyint(1) NOT NULL DEFAULT 0,
            inline_editing tinyint(1) NOT NULL DEFAULT 0,
            user_only_rows tinyint(1) NOT NULL DEFAULT 0,
            user_id_column varchar(100) DEFAULT NULL,
            allowed_roles text DEFAULT NULL,
            skin varchar(50) NOT NULL DEFAULT 'material',
            responsive tinyint(1) NOT NULL DEFAULT 1,
            auto_refresh int(11) unsigned NOT NULL DEFAULT 0,
            cache_ttl int(11) unsigned NOT NULL DEFAULT 0,
            settings longtext DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'published',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_uuid (uuid),
            UNIQUE KEY uniq_slug (slug),
            KEY idx_table_type (table_type),
            KEY idx_status (status),
            KEY idx_created_by (created_by)
        ) {$charset_collate};";

        $sql_columns = "CREATE TABLE {$columns_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            table_id bigint(20) unsigned NOT NULL,
            orig_header varchar(191) NOT NULL,
            display_header varchar(255) NOT NULL,
            column_type varchar(50) NOT NULL DEFAULT 'string',
            position int(11) unsigned NOT NULL DEFAULT 0,
            visible tinyint(1) NOT NULL DEFAULT 1,
            sortable tinyint(1) NOT NULL DEFAULT 1,
            searchable tinyint(1) NOT NULL DEFAULT 1,
            filterable tinyint(1) NOT NULL DEFAULT 1,
            filter_type varchar(50) NOT NULL DEFAULT 'text',
            editable tinyint(1) NOT NULL DEFAULT 1,
            editor_type varchar(50) NOT NULL DEFAULT 'text',
            width varchar(32) DEFAULT NULL,
            css_class varchar(191) DEFAULT NULL,
            formula text DEFAULT NULL,
            calc_total varchar(20) DEFAULT NULL,
            conditional_rules longtext DEFAULT NULL,
            responsive_hide varchar(100) DEFAULT NULL,
            settings longtext DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_table_id (table_id),
            KEY idx_table_pos (table_id, position)
        ) {$charset_collate};";

        $sql_charts = "CREATE TABLE {$charts_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            uuid char(36) NOT NULL,
            table_id bigint(20) unsigned NOT NULL,
            title varchar(255) NOT NULL,
            engine varchar(32) NOT NULL DEFAULT 'chartjs',
            chart_type varchar(50) NOT NULL DEFAULT 'bar',
            follow_filtering tinyint(1) NOT NULL DEFAULT 1,
            group_data tinyint(1) NOT NULL DEFAULT 0,
            series_config longtext DEFAULT NULL,
            options longtext DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_uuid (uuid),
            KEY idx_table_id (table_id),
            KEY idx_engine (engine)
        ) {$charset_collate};";

        $sql_rows = "CREATE TABLE {$rows_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            table_id bigint(20) unsigned NOT NULL,
            row_index bigint(20) unsigned NOT NULL DEFAULT 0,
            row_data longtext NOT NULL,
            search_text longtext DEFAULT NULL,
            owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_table_id (table_id),
            KEY idx_table_row (table_id, row_index),
            KEY idx_owner_user (table_id, owner_user_id)
        ) {$charset_collate};";

        dbDelta($sql_tables);
        dbDelta($sql_columns);
        dbDelta($sql_charts);
        dbDelta($sql_rows);
    }

    /**
     * Asigna las capacidades granulares de TablasWP al rol administrador.
     */
    private static function registerCapabilities(): void
    {
        $admin = get_role('administrator');
        if ($admin === null) {
            return;
        }

        foreach (self::CAPABILITIES as $cap) {
            $admin->add_cap($cap);
        }
    }

    /**
     * Inicializa las opciones de configuración completamente vacías.
     * Regla estricta: cero credenciales, tokens o datos de ejemplo precargados.
     */
    private static function initializeDefaultOptions(): void
    {
        $general_defaults = [
            'default_skin'            => 'material',
            'date_format'             => 'Y-m-d',
            'time_format'             => 'H:i',
            'number_format'           => '1,000.00',
            'decimal_places'          => 2,
            'rows_per_page'           => 25,
            'mcp_enabled'             => false,
            'ai_provider'             => 'gemini',
            'enabled_addons'          => [
                'master_detail'     => false,
                'powerful_filters'  => false,
                'report_builder'    => false,
                'form_bridges'      => false,
                'airtable'          => false,
            ],
        ];

        if (get_option('tablaswp_settings') === false) {
            add_option('tablaswp_settings', $general_defaults, '', 'no');
        }

        // Contenedor de credenciales cifradas (inicialmente 100% vacío).
        $empty_credentials = [
            'license_api_url'       => '',
            'license_api_anon_key'  => '',
            'google_sheets_json'    => '',
            'airtable_api_key'      => '',
            'ai_api_key'            => '',
            'mcp_secret_token'      => '',
            'external_db_profiles'  => [],
        ];

        if (get_option('tablaswp_credentials') === false) {
            add_option('tablaswp_credentials', $empty_credentials, '', 'no');
        }
    }

    /**
     * Programa la revalidación silenciosa periódica de licencia vía WP-Cron.
     */
    private static function scheduleCronEvents(): void
    {
        if (!wp_next_scheduled(LicenseManager::CRON_HOOK)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', LicenseManager::CRON_HOOK);
        }
    }
}
