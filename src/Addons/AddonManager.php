<?php
/**
 * Gestor central del ecosistema de Addons de TablasWP.
 *
 * Controla el registro, activación/desactivación por administrador y validación
 * estricta de Feature Flags a través de LicenseManager.
 *
 * @package TablasWP\Addons
 */

declare(strict_types=1);

namespace TablasWP\Addons;

use TablasWP\Security\LicenseManager;

if (!defined('ABSPATH')) {
    exit;
}

final class AddonManager
{
    /** @var array<string, AddonInterface> */
    private array $addons = [];

    /** @var array<string, bool> */
    private array $booted = [];

    private LicenseManager $license;

    public function __construct(LicenseManager $license)
    {
        $this->license = $license;
    }

    public function register(AddonInterface $addon): void
    {
        $this->addons[$addon->getSlug()] = $addon;
    }

    /**
     * Arranca únicamente los Addons activados en ajustes y autorizados por la licencia vigente.
     */
    public function bootEnabledAddons(): void
    {
        $enabled_map = $this->getEnabledMap();

        foreach ($this->addons as $slug => $addon) {
            if (empty($enabled_map[$slug])) {
                continue;
            }

            if (!$this->license->hasFeature($addon->getFeatureFlag())) {
                continue;
            }

            if (!empty($this->booted[$slug])) {
                continue;
            }

            $addon->boot();
            $this->booted[$slug] = true;
        }
    }

    /**
     * Devuelve el catálogo de Addons con su estado de activación y elegibilidad de licencia.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAll(): array
    {
        $enabled_map = $this->getEnabledMap();
        $list        = [];

        foreach ($this->addons as $slug => $addon) {
            $licensed = $this->license->hasFeature($addon->getFeatureFlag());
            $list[]   = [
                'slug'         => $slug,
                'name'         => $addon->getName(),
                'description'  => $addon->getDescription(),
                'feature_flag' => $addon->getFeatureFlag(),
                'enabled'      => !empty($enabled_map[$slug]),
                'licensed'     => $licensed,
                'active'       => !empty($this->booted[$slug]),
            ];
        }

        return $list;
    }

    /**
     * Activa o desactiva un Addon en wp_options['tablaswp_settings']['enabled_addons'].
     */
    public function setEnabled(string $slug, bool $enabled): bool
    {
        $slug = sanitize_key($slug);
        if (!isset($this->addons[$slug])) {
            return false;
        }

        if ($enabled && !$this->license->hasFeature($this->addons[$slug]->getFeatureFlag())) {
            return false;
        }

        $settings = get_option('tablaswp_settings', []);
        if (!is_array($settings)) {
            $settings = [];
        }
        if (!isset($settings['enabled_addons']) || !is_array($settings['enabled_addons'])) {
            $settings['enabled_addons'] = [];
        }

        $settings['enabled_addons'][$slug] = $enabled;

        return update_option('tablaswp_settings', $settings, false);
    }

    /**
     * @return array<string, bool>
     */
    private function getEnabledMap(): array
    {
        $settings = get_option('tablaswp_settings', []);
        if (!is_array($settings) || !isset($settings['enabled_addons']) || !is_array($settings['enabled_addons'])) {
            return [];
        }

        return array_map('boolval', $settings['enabled_addons']);
    }
}
