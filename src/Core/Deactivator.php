<?php
/**
 * Desactivador del plugin TablasWP.
 *
 * Limpia tareas programadas (WP-Cron) y transients temporales sin eliminar
 * las tablas ni los datos del usuario.
 *
 * @package TablasWP\Core
 */

declare(strict_types=1);

namespace TablasWP\Core;

use TablasWP\Security\LicenseManager;

if (!defined('ABSPATH')) {
    exit;
}

final class Deactivator
{
    /**
     * Ejecuta la desactivación del plugin.
     */
    public static function deactivate(bool $network_wide = false): void
    {
        if (is_multisite() && $network_wide) {
            $site_ids = get_sites(['fields' => 'ids']);
            foreach ($site_ids as $site_id) {
                switch_to_blog((int) $site_id);
                self::deactivateSingleSite();
                restore_current_blog();
            }
            return;
        }

        self::deactivateSingleSite();
    }

    /**
     * Limpia eventos programados del sitio actual.
     */
    private static function deactivateSingleSite(): void
    {
        $hooks = [
            LicenseManager::CRON_HOOK,
            'tablaswp_cache_refresh',
        ];

        foreach ($hooks as $hook) {
            $timestamp = wp_next_scheduled($hook);
            while ($timestamp !== false) {
                wp_unschedule_event($timestamp, $hook);
                $timestamp = wp_next_scheduled($hook);
            }
        }

        delete_transient(Updater::TRANSIENT_KEY);
        flush_rewrite_rules();
    }
}
