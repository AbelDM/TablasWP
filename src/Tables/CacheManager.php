<?php
/**
 * Gestor de Caché Inteligente para TablasWP.
 *
 * Combina WP Object Cache y Transients por tabla con TTL configurable,
 * actualización automática mediante WP-Cron e invalidación por Webhook firmado.
 *
 * @package TablasWP\Tables
 */

declare(strict_types=1);

namespace TablasWP\Tables;

if (!defined('ABSPATH')) {
    exit;
}

final class CacheManager
{
    public const CRON_HOOK   = 'tablaswp_cache_refresh';
    private const CACHE_GROUP = 'tablaswp_tables';

    /**
     * Obtiene datos cacheados de una tabla.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $table_id, string $variant = 'default'): ?array
    {
        $key = $this->buildKey($table_id, $variant);

        $in_memory = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($in_memory)) {
            return $in_memory;
        }

        $transient = get_transient($key);
        if (is_array($transient)) {
            wp_cache_set($key, $transient, self::CACHE_GROUP, 300);
            return $transient;
        }

        return null;
    }

    /**
     * Almacena datos de una tabla en Object Cache y Transient respetando su TTL.
     *
     * @param array<string, mixed> $payload
     */
    public function set(int $table_id, array $payload, int $ttl_seconds, string $variant = 'default'): bool
    {
        if ($ttl_seconds <= 0) {
            return false;
        }

        $key = $this->buildKey($table_id, $variant);
        wp_cache_set($key, $payload, self::CACHE_GROUP, $ttl_seconds);

        return set_transient($key, $payload, $ttl_seconds);
    }

    /**
     * Invalida la caché de una tabla específica (y sus variantes principales).
     */
    public function invalidate(int $table_id): void
    {
        foreach (['default', 'schema', 'rows'] as $variant) {
            $key = $this->buildKey($table_id, $variant);
            wp_cache_delete($key, self::CACHE_GROUP);
            delete_transient($key);
        }
    }

    /**
     * Programa o limpia el evento WP-Cron de refresco automático para una tabla.
     */
    public function scheduleRefresh(int $table_id, int $interval_seconds): void
    {
        $args = [$table_id];
        wp_clear_scheduled_hook(self::CRON_HOOK, $args);

        if ($interval_seconds <= 0) {
            return;
        }

        $recurrence = $interval_seconds <= HOUR_IN_SECONDS ? 'hourly' : ($interval_seconds <= 12 * HOUR_IN_SECONDS ? 'twicedaily' : 'daily');
        wp_schedule_event(time() + $interval_seconds, $recurrence, self::CRON_HOOK, $args);
    }

    /**
     * Genera la clave determinística de caché para una tabla y variante.
     */
    private function buildKey(int $table_id, string $variant): string
    {
        return 'twp_tbl_' . $table_id . '_' . sanitize_key($variant);
    }
}
