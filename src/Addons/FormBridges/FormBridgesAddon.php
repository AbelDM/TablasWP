<?php
/**
 * Addon 4: Form Bridges (Gravity Forms, Formidable Forms y Forminator Forms).
 *
 * Se registra como fuente de datos dinámica dentro de DataSourceFactory para
 * convertir envíos de formularios en tablas interactivas y gráficos en vivo.
 *
 * @package TablasWP\Addons\FormBridges
 */

declare(strict_types=1);

namespace TablasWP\Addons\FormBridges;

use RuntimeException;
use TablasWP\Addons\AddonInterface;
use TablasWP\DataSources\AbstractDataSource;
use TablasWP\DataSources\DataSourceFactory;

if (!defined('ABSPATH')) {
    exit;
}

final class FormBridgesAddon extends AbstractDataSource implements AddonInterface
{
    private DataSourceFactory $sources;

    public function __construct(DataSourceFactory $sources)
    {
        $this->sources = $sources;
    }

    public function getSlug(): string
    {
        return 'form_bridges';
    }

    public function getName(): string
    {
        return __('Form Bridges (Gravity, Formidable, Forminator)', 'tablaswp');
    }

    public function getDescription(): string
    {
        return __('Conecta envíos de Gravity Forms, Formidable Forms y Forminator Forms directamente a TablasWP.', 'tablaswp');
    }

    public function getFeatureFlag(): string
    {
        return 'addon_form_bridges';
    }

    public function boot(): void
    {
        $this->sources->register($this);
    }

    public function getType(): string
    {
        return 'form_bridge';
    }

    public function testConnection(array $config): array
    {
        try {
            $res = $this->fetch($config, ['limit' => 5]);
            return [
                'ok'      => true,
                'message' => sprintf(__('Formulario conectado (%d envíos detectados).', 'tablaswp'), $res['total']),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    public function fetch(array $config, array $context = []): array
    {
        $provider = sanitize_key((string) ($config['provider'] ?? 'gravity'));
        $form_id  = (int) ($config['form_id'] ?? 0);
        $limit    = isset($context['limit']) && (int) $context['limit'] > 0 ? (int) $context['limit'] : 500;

        if ($form_id <= 0) {
            throw new RuntimeException(__('Especifica un ID de formulario válido.', 'tablaswp'));
        }

        $rows = match ($provider) {
            'gravity'    => $this->fetchGravityForms($form_id, $limit),
            'formidable' => $this->fetchFormidableForms($form_id, $limit),
            'forminator' => $this->fetchForminatorForms($form_id, $limit),
            default      => throw new RuntimeException(sprintf(__('Proveedor de formularios no soportado: %s', 'tablaswp'), $provider)),
        };

        return [
            'columns' => $this->inferColumns($rows),
            'rows'    => $rows,
            'total'   => count($rows),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchGravityForms(int $form_id, int $limit): array
    {
        if (!class_exists(\GFAPI::class)) {
            throw new RuntimeException(__('Gravity Forms no está instalado o activo.', 'tablaswp'));
        }

        $form = \GFAPI::get_form($form_id);
        if (!is_array($form)) {
            throw new RuntimeException(__('Formulario de Gravity Forms no encontrado.', 'tablaswp'));
        }

        $field_map = [];
        foreach ((array) ($form['fields'] ?? []) as $field) {
            $fid = (string) ($field->id ?? '');
            if ($fid !== '') {
                $field_map[$fid] = sanitize_text_field((string) ($field->label ?? ('field_' . $fid)));
            }
        }

        $entries = \GFAPI::get_entries($form_id, ['status' => 'active'], null, ['offset' => 0, 'page_size' => $limit]);
        if (is_wp_error($entries) || !is_array($entries)) {
            return [];
        }

        $rows = [];
        foreach ($entries as $entry) {
            $row = [
                'entry_id'     => (int) ($entry['id'] ?? 0),
                'date_created' => (string) ($entry['date_created'] ?? ''),
            ];
            foreach ($field_map as $fid => $label) {
                $row[$label] = isset($entry[$fid]) ? (string) $entry[$fid] : '';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchFormidableForms(int $form_id, int $limit): array
    {
        if (!class_exists(\FrmEntry::class)) {
            throw new RuntimeException(__('Formidable Forms no está instalado o activo.', 'tablaswp'));
        }

        $entries = \FrmEntry::getAll(['it.form_id' => $form_id], ' ORDER BY it.created_at DESC', $limit, true);
        if (!is_array($entries)) {
            return [];
        }

        $rows = [];
        foreach ($entries as $entry) {
            $row = [
                'entry_id'   => (int) ($entry->id ?? 0),
                'created_at' => (string) ($entry->created_at ?? ''),
            ];
            foreach ((array) ($entry->metas ?? []) as $field_id => $val) {
                $row['field_' . $field_id] = is_array($val) ? implode(', ', array_map('strval', $val)) : (string) $val;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchForminatorForms(int $form_id, int $limit): array
    {
        if (!class_exists(\Forminator_API::class)) {
            throw new RuntimeException(__('Forminator Forms no está instalado o activo.', 'tablaswp'));
        }

        $entries = \Forminator_API::get_entries($form_id);
        if (is_wp_error($entries) || !is_array($entries)) {
            return [];
        }

        $rows = [];
        foreach (array_slice($entries, 0, $limit) as $entry) {
            $row = [
                'entry_id'     => (int) ($entry->entry_id ?? 0),
                'date_created' => (string) ($entry->date_created_sql ?? ''),
            ];
            foreach ((array) ($entry->meta_data ?? []) as $key => $meta) {
                $val        = is_array($meta) && array_key_exists('value', $meta) ? $meta['value'] : $meta;
                $row[$key]  = is_array($val) ? implode(', ', array_map('strval', $val)) : (string) $val;
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
