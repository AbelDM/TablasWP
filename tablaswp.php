<?php
/**
 * Plugin Name:       TablasWP
 * Plugin URI:        https://github.com/AbelDM/TablasWP
 * Description:       Plugin moderno de tablas dinámicas, gráficos interactivos, importación/exportación CSV/TXT/JSON/Excel, procesamiento Server-Side y Addons modulares para WordPress.
 * Version:           1.4.0
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            Abel Daza
 * Author URI:        https://wa.me/51994447715
 * License:           Proprietary
 * Text Domain:       tablaswp
 * Domain Path:       /languages
 *
 * @package TablasWP
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Constantes globales del plugin.
 */
define('TABLASWP_VERSION', '1.4.0');
define('TABLASWP_DB_VERSION', '1.0.0');
define('TABLASWP_MIN_PHP', '8.2.0');
define('TABLASWP_MIN_WP', '6.4');
define('TABLASWP_FILE', __FILE__);
define('TABLASWP_PATH', plugin_dir_path(__FILE__));
define('TABLASWP_URL', plugin_dir_url(__FILE__));
define('TABLASWP_BASENAME', plugin_basename(__FILE__));
define('TABLASWP_SLUG', 'tablaswp');

/**
 * Metadatos del autor y soporte oficial.
 */
define('TABLASWP_AUTHOR', 'Abel Daza');
define('TABLASWP_SUPPORT_PHONE', '+51 994447715');
define('TABLASWP_SUPPORT_WHATSAPP', 'https://wa.me/51994447715');

/**
 * Verificación temprana de versión mínima de PHP.
 */
if (version_compare(PHP_VERSION, TABLASWP_MIN_PHP, '<')) {
    add_action('admin_notices', static function (): void {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            sprintf(
                /* translators: 1: Required PHP version, 2: Current PHP version */
                esc_html__('TablasWP requiere PHP %1$s o superior. Tu servidor ejecuta actualmente PHP %2$s.', 'tablaswp'),
                esc_html(TABLASWP_MIN_PHP),
                esc_html(PHP_VERSION)
            )
        );
    });
    return;
}

/**
 * Autocargador PSR-4: prioriza vendor/autoload.php (Composer) con fallback nativo seguro.
 */
$tablaswp_autoload = TABLASWP_PATH . 'vendor/autoload.php';
if (is_readable($tablaswp_autoload)) {
    require_once $tablaswp_autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix   = 'TablasWP\\';
        $base_dir = TABLASWP_PATH . 'src/';
        $len      = strlen($prefix);

        if (strncmp($prefix, $class, $len) !== 0) {
            return;
        }

        $relative_class = substr($class, $len);
        $file           = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

        if (is_readable($file)) {
            require_once $file;
        }
    });
}

/**
 * Hooks de ciclo de vida del plugin (activación y desactivación).
 */
register_activation_hook(
    TABLASWP_FILE,
    static function (bool $network_wide = false): void {
        \TablasWP\Core\Activator::activate($network_wide);
    }
);

register_deactivation_hook(
    TABLASWP_FILE,
    static function (bool $network_wide = false): void {
        \TablasWP\Core\Deactivator::deactivate($network_wide);
    }
);

/**
 * Enlaces rápidos en el listado de plugins de WordPress.
 */
add_filter(
    'plugin_action_links_' . TABLASWP_BASENAME,
    static function (array $links): array {
        $check_url = wp_nonce_url(
            admin_url('admin-post.php?action=tablaswp_check_updates&redirect=plugins'),
            'tablaswp_check_updates_action',
            'tablaswp_nonce'
        );

        $custom_links = [
            sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=tablaswp')),
                esc_html__('Tablas', 'tablaswp')
            ),
            sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=tablaswp-settings')),
                esc_html__('Configuración', 'tablaswp')
            ),
            sprintf(
                '<a href="%s">%s</a>',
                esc_url($check_url),
                esc_html__('Buscar actualizaciones', 'tablaswp')
            ),
            sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url(TABLASWP_SUPPORT_WHATSAPP),
                esc_html__('Soporte WhatsApp', 'tablaswp')
            ),
        ];

        return array_merge($custom_links, $links);
    }
);

add_filter(
    'plugin_row_meta',
    static function (array $links, string $file): array {
        if ($file !== TABLASWP_BASENAME) {
            return $links;
        }

        $links[] = sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer">%s (%s)</a>',
            esc_url(TABLASWP_SUPPORT_WHATSAPP),
            esc_html__('Soporte Técnico', 'tablaswp'),
            esc_html(TABLASWP_SUPPORT_PHONE)
        );

        return $links;
    },
    10,
    2
);

/**
 * Inicialización principal del plugin.
 */
add_action(
    'plugins_loaded',
    static function (): void {
        \TablasWP\Core\Plugin::instance()->init();
    },
    10
);
