<?php
/**
 * Actualizador automático de TablasWP conectado a GitHub (info.json).
 *
 * Consulta el manifiesto remoto mediante wp_remote_get(), almacena en caché
 * con transients de WordPress y se integra con los filtros nativos de
 * actualización (pre_set_site_transient_update_plugins y plugins_api).
 *
 * @package TablasWP\Core
 */

declare(strict_types=1);

namespace TablasWP\Core;

use TablasWP\Security\LicenseManager;

if (!defined('ABSPATH')) {
    exit;
}

final class Updater
{
    public const TRANSIENT_KEY = 'tablaswp_github_update_info';
    private const CACHE_TTL    = 12 * HOUR_IN_SECONDS;

    /**
     * URL por defecto del manifiesto en GitHub (sobrescribible vía filtro).
     */
    private const DEFAULT_MANIFEST_URL = 'https://raw.githubusercontent.com/AbelDM/wp-plugins-updates/main/tablaswp/info.json';

    private LicenseManager $license_manager;

    public function __construct(LicenseManager $license_manager)
    {
        $this->license_manager = $license_manager;
    }

    /**
     * Registra los filtros y acciones nativos del actualizador de WordPress.
     */
    public function registerHooks(): void
    {
        add_filter('pre_set_site_transient_update_plugins', [$this, 'checkForUpdate']);
        add_filter('plugins_api', [$this, 'pluginInfo'], 20, 3);
        add_action('upgrader_process_complete', [$this, 'purgeCache'], 10, 2);
    }

    /**
     * Inyecta información de nueva versión en el transient de actualizaciones de WordPress.
     *
     * @param mixed $transient
     * @return mixed
     */
    public function checkForUpdate(mixed $transient): mixed
    {
        if (!is_object($transient) || empty($transient->checked)) {
            return $transient;
        }

        $remote = $this->fetchRemoteInfo();
        if ($remote === null) {
            return $transient;
        }

        $remote_version = isset($remote->version) ? (string) $remote->version : '';
        $requires_wp    = isset($remote->requires) ? (string) $remote->requires : TABLASWP_MIN_WP;
        $requires_php   = isset($remote->requires_php) ? (string) $remote->requires_php : TABLASWP_MIN_PHP;

        if (
            $remote_version !== '' &&
            version_compare(TABLASWP_VERSION, $remote_version, '<') &&
            version_compare(get_bloginfo('version'), $requires_wp, '>=') &&
            version_compare(PHP_VERSION, $requires_php, '>=')
        ) {
            $package = !empty($remote->download_url)
                ? esc_url_raw((string) $remote->download_url)
                : '';

            $update_obj               = new \stdClass();
            $update_obj->id           = TABLASWP_BASENAME;
            $update_obj->slug         = TABLASWP_SLUG;
            $update_obj->plugin       = TABLASWP_BASENAME;
            $update_obj->new_version  = $remote_version;
            $update_obj->url          = isset($remote->homepage) ? esc_url_raw((string) $remote->homepage) : 'https://github.com/AbelDM/TablasWP';
            $update_obj->package      = $package;
            $update_obj->tested       = isset($remote->tested) ? (string) $remote->tested : '';
            $update_obj->requires_php = $requires_php;

            if (!empty($remote->icons) && is_object($remote->icons)) {
                $update_obj->icons = (array) $remote->icons;
            } else {
                $icon_url          = TABLASWP_URL . 'assets/images/icon.svg';
                $update_obj->icons = [
                    'svg'     => $icon_url,
                    '1x'      => $icon_url,
                    '2x'      => $icon_url,
                    'default' => $icon_url,
                ];
            }

            $transient->response[TABLASWP_BASENAME] = $update_obj;
        } else {
            unset($transient->response[TABLASWP_BASENAME]);
        }

        return $transient;
    }

    /**
     * Proporciona los detalles del plugin para el modal nativo "Ver detalles" de WordPress.
     *
     * @param false|object|array<string, mixed> $result
     * @param string                            $action
     * @param object                            $args
     * @return false|object|array<string, mixed>
     */
    public function pluginInfo(mixed $result, string $action, object $args): mixed
    {
        if ($action !== 'plugin_information') {
            return $result;
        }

        if (empty($args->slug) || (string) $args->slug !== TABLASWP_SLUG) {
            return $result;
        }

        $remote = $this->fetchRemoteInfo();
        if ($remote === null) {
            return $result;
        }

        $info                = new \stdClass();
        $info->name          = isset($remote->name) ? sanitize_text_field((string) $remote->name) : 'TablasWP';
        $info->slug          = TABLASWP_SLUG;
        $info->version       = isset($remote->version) ? sanitize_text_field((string) $remote->version) : TABLASWP_VERSION;
        $info->author        = sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
            esc_url(TABLASWP_SUPPORT_WHATSAPP),
            esc_html(TABLASWP_AUTHOR)
        );
        $info->author_profile = TABLASWP_SUPPORT_WHATSAPP;
        $info->homepage       = isset($remote->homepage) ? esc_url_raw((string) $remote->homepage) : 'https://github.com/AbelDM/TablasWP';
        $info->requires       = isset($remote->requires) ? sanitize_text_field((string) $remote->requires) : TABLASWP_MIN_WP;
        $info->tested         = isset($remote->tested) ? sanitize_text_field((string) $remote->tested) : '';
        $info->requires_php   = isset($remote->requires_php) ? sanitize_text_field((string) $remote->requires_php) : TABLASWP_MIN_PHP;
        $info->last_updated   = isset($remote->last_updated) ? sanitize_text_field((string) $remote->last_updated) : '';
        $info->download_link  = !empty($remote->download_url)
            ? esc_url_raw((string) $remote->download_url)
            : '';

        if (!empty($remote->icons) && is_object($remote->icons)) {
            $info->icons = (array) $remote->icons;
        } else {
            $icon_url    = TABLASWP_URL . 'assets/images/icon.svg';
            $info->icons = [
                'svg'     => $icon_url,
                '1x'      => $icon_url,
                '2x'      => $icon_url,
                'default' => $icon_url,
            ];
        }

        $sections = [];
        if (isset($remote->sections) && is_object($remote->sections)) {
            foreach ((array) $remote->sections as $key => $html) {
                $sections[sanitize_key((string) $key)] = wp_kses_post((string) $html);
            }
        }

        if (empty($sections['description'])) {
            $sections['description'] = esc_html__(
                'TablasWP: Motor empresarial de tablas dinámicas, gráficos interactivos, IA y Addons para WordPress.',
                'tablaswp'
            );
        }

        $info->sections = $sections;

        if (isset($remote->banners) && is_object($remote->banners)) {
            $info->banners = [
                'low'  => isset($remote->banners->low) ? esc_url_raw((string) $remote->banners->low) : '',
                'high' => isset($remote->banners->high) ? esc_url_raw((string) $remote->banners->high) : '',
            ];
        }

        return $info;
    }

    /**
     * Limpia el transient de caché tras completar una actualización del plugin.
     *
     * @param \WP_Upgrader         $upgrader
     * @param array<string, mixed> $options
     */
    public function purgeCache(\WP_Upgrader $upgrader, array $options): void
    {
        if (
            ($options['action'] ?? '') === 'update' &&
            ($options['type'] ?? '') === 'plugin'
        ) {
            delete_transient(self::TRANSIENT_KEY);
        }
    }

    /**
     * Obtiene y cachea el manifiesto info.json desde GitHub.
     */
    public function fetchRemoteInfo(bool $force_refresh = false): ?\stdClass
    {
        if (!$force_refresh) {
            $cached = get_transient(self::TRANSIENT_KEY);
            if ($cached instanceof \stdClass) {
                return $cached;
            }
            if ($cached === 'error') {
                return null;
            }
        }

        $manifest_url = apply_filters('tablaswp_updater_manifest_url', self::DEFAULT_MANIFEST_URL);
        if (!is_string($manifest_url) || $manifest_url === '') {
            return null;
        }

        $response = wp_remote_get(esc_url_raw($manifest_url), [
            'timeout'     => 15,
            'redirection' => 3,
            'sslverify'   => true,
            'headers'     => [
                'Accept'     => 'application/json',
                'User-Agent' => 'TablasWP-Updater/' . TABLASWP_VERSION . '; ' . home_url('/'),
            ],
        ]);

        if (
            is_wp_error($response) ||
            (int) wp_remote_retrieve_response_code($response) !== 200
        ) {
            // Caché corta de error (15 min) para no penalizar cada carga del admin.
            set_transient(self::TRANSIENT_KEY, 'error', 15 * MINUTE_IN_SECONDS);
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body);

        if (!$data instanceof \stdClass || empty($data->version)) {
            set_transient(self::TRANSIENT_KEY, 'error', 15 * MINUTE_IN_SECONDS);
            return null;
        }

        set_transient(self::TRANSIENT_KEY, $data, self::CACHE_TTL);

        return $data;
    }

    /**
     * Fuerza una comprobación inmediata de actualizaciones limpiando cachés y transients.
     *
     * @return array{has_update: bool, current_version: string, latest_version: string, message: string}
     */
    public function forceCheck(): array
    {
        delete_transient(self::TRANSIENT_KEY);
        delete_site_transient('update_plugins');

        $remote = $this->fetchRemoteInfo(true);
        if (function_exists('wp_update_plugins')) {
            wp_update_plugins();
        }

        if ($remote === null || empty($remote->version)) {
            return [
                'has_update'      => false,
                'current_version' => TABLASWP_VERSION,
                'latest_version'  => TABLASWP_VERSION,
                'message'         => __('No se pudo consultar el servidor de actualizaciones en GitHub. Intenta nuevamente en unos momentos.', 'tablaswp'),
            ];
        }

        $latest     = sanitize_text_field((string) $remote->version);
        $has_update = version_compare(TABLASWP_VERSION, $latest, '<');

        return [
            'has_update'      => $has_update,
            'current_version' => TABLASWP_VERSION,
            'latest_version'  => $latest,
            'message'         => $has_update
                ? sprintf(
                    /* translators: 1: Latest version, 2: Current version */
                    __('¡Nueva versión disponible: TablasWP v%1$s! (Actual: v%2$s). Puedes actualizar ahora desde la página de Plugins.', 'tablaswp'),
                    $latest,
                    TABLASWP_VERSION
                )
                : sprintf(
                    /* translators: %s: Current version */
                    __('TablasWP está actualizado. Tienes la última versión disponible (v%s).', 'tablaswp'),
                    TABLASWP_VERSION
                ),
        ];
    }
}
