<?php
/**
 * Fábrica y registro central de conectores de fuentes de datos de TablasWP.
 *
 * Aplica control de Feature Flags mediante LicenseManager para conectores Premium.
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use RuntimeException;
use TablasWP\Security\Encryption;
use TablasWP\Security\LicenseManager;
use TablasWP\Tables\RowRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class DataSourceFactory
{
    /** @var array<string, DataSourceInterface> */
    private array $sources = [];

    private LicenseManager $license_manager;

    public function __construct(
        LicenseManager $license_manager,
        Encryption $encryption,
        RowRepository $row_repository
    ) {
        $this->license_manager = $license_manager;

        $this->register(new SimpleTableSource($row_repository));

        $file_source = new FileSource();
        foreach (['csv', 'excel', 'json', 'xml', 'serialized'] as $file_type) {
            $this->sources[$file_type] = $file_source;
        }

        $this->register(new GoogleSheetsSource($encryption));
        $this->register(new SqlSource());
        $this->register(new ExternalDbSource($encryption, $license_manager));

        $wp_source = new WpQuerySource();
        $this->sources['wp_query']    = $wp_source;
        $this->sources['woocommerce'] = $wp_source;
    }

    /**
     * Permite registrar conectores adicionales (p. ej. Addon Airtable o Form Bridges en Fase 6).
     */
    public function register(DataSourceInterface $source): void
    {
        $this->sources[$source->getType()] = $source;
    }

    /**
     * Resuelve el conector para el tipo de tabla solicitado.
     */
    public function make(string $type): DataSourceInterface
    {
        $type = sanitize_key($type);
        if (!isset($this->sources[$type])) {
            throw new RuntimeException(
                sprintf(__('Tipo de fuente de datos no soportado: %s', 'tablaswp'), $type)
            );
        }

        if ($type === 'external_db' && !$this->license_manager->hasFeature('external_db')) {
            throw new RuntimeException(
                __('El conector de bases de datos externas requiere una licencia activa con el módulo External DB.', 'tablaswp')
            );
        }

        return $this->sources[$type];
    }

    /**
     * Devuelve la lista de tipos de fuente registrados.
     *
     * @return string[]
     */
    public function getAvailableTypes(): array
    {
        return array_keys($this->sources);
    }
}
