<?php
/**
 * Gestor de módulos y características de TablasWP (Modo Abierto sin licencia).
 *
 * Todas las funciones Core, Premium, Gráficos, TablasWP AI, MCP y Addons
 * están habilitadas libremente sin requerir activación de clave de licencia.
 *
 * @package TablasWP\Security
 */

declare(strict_types=1);

namespace TablasWP\Security;

if (!defined('ABSPATH')) {
    exit;
}

final class LicenseManager
{
    public const CRON_HOOK = 'tablaswp_license_revalidation';

    /**
     * Catálogo completo de módulos habilitados en TablasWP.
     *
     * @var string[]
     */
    public const FEATURES = [
        'core_crud',
        'server_side',
        'external_db',
        'charts_premium',
        'ai_assistant',
        'mcp_endpoint',
        'addon_master_detail',
        'addon_powerful_filters',
        'addon_report_builder',
        'addon_form_bridges',
        'addon_airtable',
    ];

    public function __construct(?Encryption $encryption = null)
    {
        // Modo abierto: no requiere validación de licencia.
    }

    /**
     * Registra hooks (sin avisos ni bloqueos de licencia).
     */
    public function registerHooks(): void
    {
        // Limpiar cualquier cron de licencia previo si existiera.
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp !== false) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    /**
     * Normaliza el dominio actual a partir de home_url().
     */
    public function getNormalizedDomain(): string
    {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }

        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * En modo abierto el plugin siempre es válido y utilizable.
     */
    public function isValid(): bool
    {
        return true;
    }

    /**
     * Permite crear y editar tablas, gráficos y Addons sin restricciones de licencia.
     */
    public function canCreateOrEdit(): bool
    {
        return true;
    }

    /**
     * Todas las funcionalidades y Addons están habilitados en modo abierto.
     */
    public function hasFeature(string $feature): bool
    {
        return in_array($feature, self::FEATURES, true);
    }

    /**
     * Devuelve el estado abierto del plugin.
     *
     * @return array{
     *     valid: bool,
     *     status: string,
     *     domain: string,
     *     tier: string,
     *     features: string[],
     *     expires_at: int,
     *     license_expires_at: int
     * }
     */
    public function getStatus(): array
    {
        return [
            'valid'              => true,
            'status'             => 'open',
            'domain'             => $this->getNormalizedDomain(),
            'tier'               => 'open',
            'features'           => self::FEATURES,
            'expires_at'         => 0,
            'license_expires_at' => 0,
        ];
    }

    /**
     * Cabeceras básicas de identificación para proxies opcionales.
     *
     * @return array<string, string>
     */
    public function getRemoteProxyHeaders(): array
    {
        return [
            'X-TWP-Domain'  => $this->getNormalizedDomain(),
            'X-TWP-Version' => TABLASWP_VERSION,
        ];
    }
}
