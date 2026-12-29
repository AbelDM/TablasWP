<?php
/**
 * Addon 5: Airtable Connector.
 *
 * Sincronización en vivo vía Airtable REST API v0 usando el Personal Access Token
 * almacenado cifrado (AES-256-CBC) en wp_options['tablaswp_credentials']['airtable_api_key'].
 *
 * @package TablasWP\Addons\Airtable
 */

declare(strict_types=1);

namespace TablasWP\Addons\Airtable;

use RuntimeException;
use TablasWP\Addons\AddonInterface;
use TablasWP\DataSources\AbstractDataSource;
use TablasWP\DataSources\DataSourceFactory;
use TablasWP\Security\Encryption;

if (!defined('ABSPATH')) {
    exit;
}

final class AirtableAddon extends AbstractDataSource implements AddonInterface
{
    private const API_BASE = 'https://api.airtable.com/v0/';

    private DataSourceFactory $sources;
    private Encryption $encryption;

    public function __construct(DataSourceFactory $sources, Encryption $encryption)
    {
        $this->sources    = $sources;
        $this->encryption = $encryption;
    }

    public function getSlug(): string
    {
        return 'airtable';
    }

    public function getName(): string
    {
        return __('Airtable Connector', 'tablaswp');
    }

    public function getDescription(): string
    {
        return __('Sincronización en vivo con bases y vistas de Airtable mediante API REST cifrada.', 'tablaswp');
    }

    public function getFeatureFlag(): string
    {
        return 'addon_airtable';
    }

    public function boot(): void
    {
        $this->sources->register($this);
    }

    public function getType(): string
    {
        return 'airtable';
    }

    public function testConnection(array $config): array
    {
        try {
            $res = $this->fetch($config, ['limit' => 5]);
            return [
                'ok'      => true,
                'message' => sprintf(__('Conexión con Airtable exitosa (%d registros recuperados).', 'tablaswp'), $res['total']),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    public function fetch(array $config, array $context = []): array
    {
        $token = $this->getDecryptedToken();
        if ($token === '') {
            throw new RuntimeException(__('Configura tu Airtable API Token en TablasWP > Configuración.', 'tablaswp'));
        }

        $base_id    = sanitize_text_field(trim((string) ($config['base_id'] ?? '')));
        $table_name = sanitize_text_field(trim((string) ($config['table_name'] ?? '')));
        $view       = sanitize_text_field(trim((string) ($config['view'] ?? '')));

        if ($base_id === '' || $table_name === '') {
            throw new RuntimeException(__('Especifica base_id y table_name para conectar con Airtable.', 'tablaswp'));
        }

        $max_records = isset($context['limit']) && (int) $context['limit'] > 0 ? (int) $context['limit'] : 1000;
        $rows        = [];
        $offset      = '';

        do {
            $query_args = ['pageSize' => min(100, $max_records - count($rows))];
            if ($view !== '') {
                $query_args['view'] = $view;
            }
            if ($offset !== '') {
                $query_args['offset'] = $offset;
            }

            $url = add_query_arg(
                $query_args,
                self::API_BASE . rawurlencode($base_id) . '/' . rawurlencode($table_name)
            );

            $response = wp_safe_remote_get($url, [
                'timeout'   => 20,
                'sslverify' => true,
                'headers'   => [
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ],
            ]);

            if (is_wp_error($response)) {
                throw new RuntimeException($response->get_error_message());
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            $body = json_decode(wp_remote_retrieve_body($response), true);

            if ($code < 200 || $code >= 300 || !is_array($body) || !isset($body['records'])) {
                $err = is_array($body) && isset($body['error']['message']) ? (string) $body['error']['message'] : 'HTTP ' . $code;
                throw new RuntimeException(__('Error de Airtable API: ', 'tablaswp') . sanitize_text_field($err));
            }

            foreach ((array) $body['records'] as $record) {
                if (!is_array($record) || !isset($record['fields']) || !is_array($record['fields'])) {
                    continue;
                }
                $flat = ['airtable_id' => (string) ($record['id'] ?? '')];
                foreach ($record['fields'] as $k => $v) {
                    $flat[(string) $k] = is_scalar($v) || $v === null ? ($v ?? '') : implode(', ', array_map('strval', (array) $v));
                }
                $rows[] = $flat;
            }

            $offset = isset($body['offset']) && is_string($body['offset']) ? $body['offset'] : '';
        } while ($offset !== '' && count($rows) < $max_records);

        return [
            'columns' => $this->inferColumns($rows),
            'rows'    => $rows,
            'total'   => count($rows),
        ];
    }

    private function getDecryptedToken(): string
    {
        $creds = get_option('tablaswp_credentials', []);
        if (!is_array($creds) || empty($creds['airtable_api_key']) || !is_string($creds['airtable_api_key'])) {
            return '';
        }

        return $this->encryption->decrypt($creds['airtable_api_key']);
    }
}
