<?php
/**
 * Conector de Google Sheets (hojas públicas y privadas vía Google Sheets API v4).
 *
 * Para hojas privadas firma JWT RS256 nativamente con OpenSSL usando el JSON de
 * Service Account almacenado cifrado en wp_options (cero credenciales hardcodeadas).
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use RuntimeException;
use TablasWP\Security\Encryption;

if (!defined('ABSPATH')) {
    exit;
}

final class GoogleSheetsSource extends AbstractDataSource
{
    private const SHEETS_SCOPE = 'https://www.googleapis.com/auth/spreadsheets.readonly';
    private const TOKEN_CACHE  = 'tablaswp_gsheets_oauth_token';

    private Encryption $encryption;

    public function __construct(Encryption $encryption)
    {
        $this->encryption = $encryption;
    }

    public function getType(): string
    {
        return 'google_sheets';
    }

    public function testConnection(array $config): array
    {
        try {
            $result = $this->fetch($config, ['limit' => 5]);
            return [
                'ok'      => true,
                'message' => sprintf(
                    __('Conexión con Google Sheets exitosa (%d columnas, %d filas).', 'tablaswp'),
                    count($result['columns']),
                    $result['total']
                ),
            ];
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function fetch(array $config, array $context = []): array
    {
        $spreadsheet_id = $this->extractSpreadsheetId((string) ($config['spreadsheet_url'] ?? $config['spreadsheet_id'] ?? ''));
        if ($spreadsheet_id === '') {
            throw new RuntimeException(__('URL o ID de Google Spreadsheet inválido.', 'tablaswp'));
        }

        $is_private = !empty($config['is_private']);
        $range      = sanitize_text_field((string) ($config['range'] ?? 'A1:ZZ10000'));
        $gid        = sanitize_text_field((string) ($config['gid'] ?? '0'));

        $rows = $is_private
            ? $this->fetchPrivateSheet($spreadsheet_id, $range)
            : $this->fetchPublicSheet($spreadsheet_id, $gid);

        $total = count($rows);
        if (isset($context['limit']) && (int) $context['limit'] > 0) {
            $rows = array_slice($rows, 0, (int) $context['limit']);
        }

        return [
            'columns' => $this->inferColumns($rows),
            'rows'    => $rows,
            'total'   => $total,
        ];
    }

    /**
     * Descarga una hoja pública de Google Sheets mediante su endpoint CSV oficial.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchPublicSheet(string $spreadsheet_id, string $gid): array
    {
        $url = sprintf(
            'https://docs.google.com/spreadsheets/d/%s/export?format=csv&gid=%s',
            rawurlencode($spreadsheet_id),
            rawurlencode($gid)
        );

        $csv = $this->readSourceContent($url);

        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            throw new RuntimeException(__('No se pudo procesar la respuesta CSV de Google Sheets.', 'tablaswp'));
        }

        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv);
        rewind($handle);

        $headers = fgetcsv($handle, 0, ',', '"', '\\');
        if (!is_array($headers) || $headers === []) {
            fclose($handle);
            return [];
        }

        $headers = array_map(static fn($h, $i): string => trim((string) $h) !== '' ? trim((string) $h) : 'col_' . ($i + 1), $headers, array_keys($headers));
        $rows    = [];

        while (($line = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if ($line === [null] || $line === []) {
                continue;
            }
            $row = [];
            foreach ($headers as $idx => $h) {
                $row[$h] = $line[$idx] ?? '';
            }
            $rows[] = $row;
        }

        fclose($handle);
        return $rows;
    }

    /**
     * Consulta una hoja privada usando Google Sheets API v4 con Bearer Token OAuth2.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchPrivateSheet(string $spreadsheet_id, string $range): array
    {
        $token = $this->getAccessToken();
        $url   = sprintf(
            'https://sheets.googleapis.com/v4/spreadsheets/%s/values/%s',
            rawurlencode($spreadsheet_id),
            rawurlencode($range)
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
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200 || !is_array($data) || !isset($data['values']) || !is_array($data['values'])) {
            $err = is_array($data) && isset($data['error']['message']) ? (string) $data['error']['message'] : 'HTTP ' . $code;
            throw new RuntimeException(__('Error de Google Sheets API: ', 'tablaswp') . sanitize_text_field($err));
        }

        $values = $data['values'];
        if ($values === []) {
            return [];
        }

        $header_row = array_shift($values);
        if (!is_array($header_row)) {
            return [];
        }

        $headers = array_map(static fn($h, $i): string => trim((string) $h) !== '' ? trim((string) $h) : 'col_' . ($i + 1), $header_row, array_keys($header_row));

        $rows = [];
        foreach ($values as $line) {
            if (!is_array($line)) {
                continue;
            }
            $row = [];
            foreach ($headers as $idx => $h) {
                $row[$h] = $line[$idx] ?? '';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Obtiene y cachea un Access Token OAuth2 firmando un JWT RS256 desde la Service Account cifrada.
     */
    private function getAccessToken(): string
    {
        $cached = get_transient(self::TOKEN_CACHE);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $creds = get_option('tablaswp_credentials', []);
        if (!is_array($creds) || empty($creds['google_sheets_json']) || !is_string($creds['google_sheets_json'])) {
            throw new RuntimeException(__('Configura las credenciales JSON de Google Service Account en TablasWP > Configuración.', 'tablaswp'));
        }

        $json_raw = $this->encryption->decrypt($creds['google_sheets_json']);
        $sa       = json_decode($json_raw, true);

        if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key'])) {
            throw new RuntimeException(__('El JSON de Service Account de Google no es válido o está incompleto.', 'tablaswp'));
        }

        $token_uri = isset($sa['token_uri']) && is_string($sa['token_uri']) ? $sa['token_uri'] : 'https://oauth2.googleapis.com/token';
        $now       = time();

        $header  = $this->base64UrlEncode((string) wp_json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim   = $this->base64UrlEncode((string) wp_json_encode([
            'iss'   => (string) $sa['client_email'],
            'scope' => self::SHEETS_SCOPE,
            'aud'   => $token_uri,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $signature = '';
        $signed    = openssl_sign($header . '.' . $claim, $signature, (string) $sa['private_key'], OPENSSL_ALGO_SHA256);
        if (!$signed) {
            throw new RuntimeException(__('No se pudo firmar el JWT RS256 para Google Sheets.', 'tablaswp'));
        }

        $jwt = $header . '.' . $claim . '.' . $this->base64UrlEncode($signature);

        $response = wp_safe_remote_post($token_uri, [
            'timeout'   => 15,
            'sslverify' => true,
            'body'      => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ],
        ]);

        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($decoded) || empty($decoded['access_token'])) {
            throw new RuntimeException(__('Google OAuth2 rechazó la solicitud de token.', 'tablaswp'));
        }

        $token = (string) $decoded['access_token'];
        $ttl   = max(60, ((int) ($decoded['expires_in'] ?? 3600)) - 120);
        set_transient(self::TOKEN_CACHE, $token, $ttl);

        return $token;
    }

    private function extractSpreadsheetId(string $input): string
    {
        $input = trim($input);
        if (preg_match('/\/spreadsheets\/d\/([a-zA-Z0-9-_]+)/', $input, $matches) === 1) {
            return $matches[1];
        }

        return preg_match('/^[a-zA-Z0-9-_]{20,}$/', $input) === 1 ? $input : '';
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
