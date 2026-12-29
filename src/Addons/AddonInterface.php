<?php
/**
 * Contrato estándar para todos los Addons modulares de TablasWP.
 *
 * @package TablasWP\Addons
 */

declare(strict_types=1);

namespace TablasWP\Addons;

if (!defined('ABSPATH')) {
    exit;
}

interface AddonInterface
{
    /**
     * Slug único del Addon (ej. master_detail, powerful_filters, report_builder, form_bridges, airtable).
     */
    public function getSlug(): string;

    /**
     * Nombre visible en el panel de Addons.
     */
    public function getName(): string;

    /**
     * Descripción breve de funcionalidades.
     */
    public function getDescription(): string;

    /**
     * Feature Flag requerido en LicenseManager para habilitar el Addon.
     */
    public function getFeatureFlag(): string;

    /**
     * Inicializa los hooks, rutas REST, shortcodes o conectores del Addon.
     */
    public function boot(): void;
}
