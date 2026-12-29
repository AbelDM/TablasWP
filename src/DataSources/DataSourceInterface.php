<?php
/**
 * Contrato común para todos los conectores de fuentes de datos de TablasWP.
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

if (!defined('ABSPATH')) {
    exit;
}

interface DataSourceInterface
{
    /**
     * Identificador único del tipo de fuente (simple, csv, excel, json, xml, serialized, google_sheets, sql, external_db, wp_query, woocommerce).
     */
    public function getType(): string;

    /**
     * Prueba la conectividad o validez de la configuración sin modificar datos.
     *
     * @param array<string, mixed> $config
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $config): array;

    /**
     * Obtiene las filas y columnas normalizadas desde la fuente de datos.
     *
     * @param array<string, mixed> $config  Configuración source_config de la tabla.
     * @param array<string, mixed> $context Contexto de consulta (table, page, per_page, search, etc.).
     * @return array{
     *     columns: array<int, array<string, mixed>>,
     *     rows: array<int, array<string, mixed>>,
     *     total: int
     * }
     */
    public function fetch(array $config, array $context = []): array;
}
