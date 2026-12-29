<?php
/**
 * Gestor de Licencias y Protección Anti-Copia / Anti-Nulled de TablasWP.
 *
 * - Vincula estrictamente la license_key al dominio normalizado (home_url()) mediante HMAC-SHA256.
 * - Valida remotamente contra un servidor REST (Supabase Edge Function / servidor propio).
 * - Almacena un token de sesión firmado localmente con caducidad y detección de clonación.
 * - Revalida silenciosamente vía WP-Cron cada 24/48 horas.
 * - Controla los Feature Flags de módulos Premium y Addons.
 * - Provee cabeceras firmadas para endpoints remotos de IA/plantillas (anti-nulled real).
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
    public const CRON_HOOK           = 'tablaswp_license_revalidation';
    private const OPTION_LICENSE_KEY = 'tablaswp_license_key';
    private const OPTION_SESSION     = 'tablaswp_license_session';
    private const SESSION_TTL        = 48 * HOUR_IN_SECONDS;
    private const GRACE_TTL          = 48 * HOUR_IN_SECONDS;

    /**
     * Catálogo de Feature Flags controlados por la licencia validada.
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

    private Encryption $encryption;

    /** @var array<string, mixed>|null */
    private ?array $cached_session = null;

    public function __construct(?Encryption $encryption = null)
    {
        $this->encryption = $encryption ?? new Encryption();
    }

    /**
     * Registra los hooks de WP-Cron y avisos administrativos.
     */
    public function registerHooks(): void
    {
        add_action(self::CRON_HOOK, [$this, 'runScheduledRevalidation']);
        add_action('admin_notices', [$this, 'renderAdminNotice']);
    }

    /**
     * Normaliza el dominio actual a partir de home_url() para vinculación estricta.
     */
    public function getNormalizedDomain(): string
    {
        $url  = home_url('/');
        $host = wp_parse_url($url, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return '';
        }

        $host = strtolower(trim($host));
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return $host;
    }

    /**
     * Genera la huella única HMAC-SHA256 que vincula license_key + dominio normalizado.
     */
    public function computeDomainHash(string $license_key, ?string $domain = null): string
    {
        $target_domain = $domain ?? $this->getNormalizedDomain();
        $secret        = $this->getSigningSecret();

        return hash_hmac(
            'sha256',
            strtolower(trim($target_domain)) . '|' . trim($license_key) . '|' . TABLASWP_SLUG,
            $secret
        );
    }

    /**
     * Activa una licencia remotamente contra el endpoint configurado (Supabase / REST propio).
     *
     * @return array{success: bool, status: string, message: string}
     */
    public function activate(string $license_key): array
    {
        $license_key = sanitize_text_field(trim($license_key));
        if ($license_key === '') {
            return [
                'success' => false,
                'status'  => 'missing_key',
                'message' => __('Debes ingresar una clave de licencia válida.', 'tablaswp'),
            ];
        }

        $api_url = $this->getLicenseApiUrl();
        if ($api_url === '') {
            return [
                'success' => false,
                'status'  => 'missing_endpoint',
                'message' => __('Configura primero la URL del servidor de licencias en Ajustes de TablasWP.', 'tablaswp'),
            ];
        }

        $domain      = $this->getNormalizedDomain();
        $domain_hash = $this->computeDomainHash($license_key, $domain);

        $response = $this->remoteRequest(
            trailingslashit($api_url) . 'activate',
            [
                'license_key'    => $license_key,
                'domain'         => $domain,
                'domain_hash'    => $domain_hash,
                'plugin_slug'    => TABLASWP_SLUG,
                'plugin_version' => TABLASWP_VERSION,
                'wp_version'     => get_bloginfo('version'),
                'php_version'    => PHP_VERSION,
            ]
        );

        if (!$response['ok']) {
            return [
                'success' => false,
                'status'  => $response['code'],
                'message' => $response['message'],
            ];
        }

        $data = $response['data'];
        if (empty($data['valid'])) {
            return [
                'success' => false,
                'status'  => sanitize_key((string) ($data['status'] ?? 'invalid')),
                'message' => sanitize_text_field((string) ($data['message'] ?? __('Licencia rechazada por el servidor.', 'tablaswp'))),
            ];
        }

        $this->encryption->encryptOption(self::OPTION_LICENSE_KEY, $license_key);
        $this->storeSignedSession($license_key, $domain, $domain_hash, $data);

        return [
            'success' => true,
            'status'  => 'active',
            'message' => __('Licencia activada y vinculada correctamente a este dominio.', 'tablaswp'),
        ];
    }

    /**
     * Desactiva la licencia en el servidor remoto y limpia la sesión local.
     *
     * @return array{success: bool, status: string, message: string}
     */
    public function deactivate(): array
    {
        $license_key = $this->getStoredLicenseKey();
        $api_url     = $this->getLicenseApiUrl();

        if ($license_key !== '' && $api_url !== '') {
            $domain = $this->getNormalizedDomain();
            $this->remoteRequest(
                trailingslashit($api_url) . 'deactivate',
                [
                    'license_key' => $license_key,
                    'domain'      => $domain,
                    'domain_hash' => $this->computeDomainHash($license_key, $domain),
                    'plugin_slug' => TABLASWP_SLUG,
                ]
            );
        }

        delete_option(self::OPTION_LICENSE_KEY);
        delete_option(self::OPTION_SESSION);
        $this->cached_session = null;

        return [
            'success' => true,
            'status'  => 'inactive',
            'message' => __('Licencia desactivada en este dominio.', 'tablaswp'),
        ];
    }

    /**
     * Ejecuta la revalidación silenciosa (invocada por WP-Cron o manualmente).
     *
     * @return array{success: bool, status: string, message: string}
     */
    public function revalidate(bool $force = false): array
    {
        $license_key = $this->getStoredLicenseKey();
        if ($license_key === '') {
            return [
                'success' => false,
                'status'  => 'inactive',
                'message' => __('No hay una licencia configurada.', 'tablaswp'),
            ];
        }

        $session = $this->readSignedSession();
        if (!$force && $session !== null && ($session['status'] ?? '') === 'active') {
            $refresh_threshold = (int) ($session['issued_at'] ?? 0) + (24 * HOUR_IN_SECONDS);
            if (time() < $refresh_threshold) {
                return [
                    'success' => true,
                    'status'  => 'active',
                    'message' => __('Sesión de licencia vigente.', 'tablaswp'),
                ];
            }
        }

        $api_url = $this->getLicenseApiUrl();
        if ($api_url === '') {
            return [
                'success' => false,
                'status'  => 'missing_endpoint',
                'message' => __('URL del servidor de licencias no configurada.', 'tablaswp'),
            ];
        }

        $domain      = $this->getNormalizedDomain();
        $domain_hash = $this->computeDomainHash($license_key, $domain);

        $response = $this->remoteRequest(
            trailingslashit($api_url) . 'validate',
            [
                'license_key'    => $license_key,
                'domain'         => $domain,
                'domain_hash'    => $domain_hash,
                'plugin_slug'    => TABLASWP_SLUG,
                'plugin_version' => TABLASWP_VERSION,
            ]
        );

        // Si el servidor remoto está temporalmente inaccesible, respetar periodo de gracia sin bloquear de golpe.
        if (!$response['ok'] && $response['code'] === 'network_error') {
            return [
                'success' => $this->isValid(),
                'status'  => $this->isValid() ? 'grace_period' : 'unreachable',
                'message' => $response['message'],
            ];
        }

        $data = $response['data'];
        if (!$response['ok'] || empty($data['valid'])) {
            $new_status = sanitize_key((string) ($data['status'] ?? 'revoked'));
            $this->storeRevokedSession($domain, $new_status);

            return [
                'success' => false,
                'status'  => $new_status,
                'message' => sanitize_text_field((string) ($data['message'] ?? __('Licencia inválida o revocada.', 'tablaswp'))),
            ];
        }

        $this->storeSignedSession($license_key, $domain, $domain_hash, $data);

        return [
            'success' => true,
            'status'  => 'active',
            'message' => __('Licencia revalidada correctamente.', 'tablaswp'),
        ];
    }

    /**
     * Callback de WP-Cron para revalidación silenciosa periódica.
     */
    public function runScheduledRevalidation(): void
    {
        $this->revalidate(false);
    }

    /**
     * Verifica si la licencia actual es válida, está firmada correctamente y coincide con el dominio.
     */
    public function isValid(): bool
    {
        $status = $this->getStatus();
        return $status['valid'] === true;
    }

    /**
     * Determina si el usuario puede crear o editar tablas, gráficos y Addons.
     */
    public function canCreateOrEdit(): bool
    {
        return $this->isValid() && $this->hasFeature('core_crud');
    }

    /**
     * Verifica un Feature Flag específico controlado por el token de licencia validado.
     */
    public function hasFeature(string $feature): bool
    {
        $status = $this->getStatus();
        if (!$status['valid']) {
            return false;
        }

        $features = $status['features'];
        return in_array('*', $features, true) || in_array($feature, $features, true);
    }

    /**
     * Devuelve el estado detallado de la licencia (con detección de clonación de dominio).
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
        $current_domain = $this->getNormalizedDomain();
        $default        = [
            'valid'              => false,
            'status'             => 'inactive',
            'domain'             => $current_domain,
            'tier'               => 'none',
            'features'           => [],
            'expires_at'         => 0,
            'license_expires_at' => 0,
        ];

        $license_key = $this->getStoredLicenseKey();
        if ($license_key === '') {
            return $default;
        }

        $session = $this->readSignedSession();
        if ($session === null) {
            $default['status'] = 'tampered_or_missing_session';
            return $default;
        }

        // Detección estricta de clonación / migración no autorizada de dominio.
        $expected_domain_hash = $this->computeDomainHash($license_key, $current_domain);
        if (
            !isset($session['domain_hash']) ||
            !is_string($session['domain_hash']) ||
            !hash_equals($expected_domain_hash, $session['domain_hash'])
        ) {
            $default['status'] = 'domain_mismatch';
            return $default;
        }

        $session_status = (string) ($session['status'] ?? 'inactive');
        if ($session_status !== 'active') {
            $default['status'] = $session_status;
            return $default;
        }

        $now                = time();
        $session_expires    = (int) ($session['expires_at'] ?? 0);
        $grace_until        = (int) ($session['grace_until'] ?? 0);
        $license_expires_at = (int) ($session['license_expires_at'] ?? 0);

        if ($license_expires_at > 0 && $now > $license_expires_at) {
            $default['status']             = 'expired';
            $default['license_expires_at'] = $license_expires_at;
            return $default;
        }

        if ($now > $grace_until) {
            $default['status']     = 'revalidation_required';
            $default['expires_at'] = $session_expires;
            return $default;
        }

        $raw_features = is_array($session['features'] ?? null) ? $session['features'] : [];
        $features     = array_values(array_filter(array_map('strval', $raw_features)));

        return [
            'valid'              => true,
            'status'             => $now <= $session_expires ? 'active' : 'grace_period',
            'domain'             => $current_domain,
            'tier'               => sanitize_key((string) ($session['tier'] ?? 'enterprise')),
            'features'           => $features,
            'expires_at'         => $session_expires,
            'license_expires_at' => $license_expires_at,
        ];
    }

    /**
     * Genera cabeceras autenticadas para consumir endpoints remotos propios (IA / Plantillas),
     * garantizando que una copia nulled no pueda autenticarse ante el backend remoto.
     *
     * @return array<string, string>
     */
    public function getRemoteProxyHeaders(): array
    {
        $license_key = $this->getStoredLicenseKey();
        if ($license_key === '' || !$this->isValid()) {
            return [];
        }

        $domain    = $this->getNormalizedDomain();
        $timestamp = (string) time();
        $session   = $this->readSignedSession();
        $token     = is_string($session['remote_token'] ?? null) ? $session['remote_token'] : '';

        $signature = hash_hmac(
            'sha256',
            $license_key . '|' . $domain . '|' . $timestamp,
            $token !== '' ? $token : $this->getSigningSecret()
        );

        return [
            'X-TWP-License'   => $license_key,
            'X-TWP-Domain'    => $domain,
            'X-TWP-Timestamp' => $timestamp,
            'X-TWP-Signature' => $signature,
            'X-TWP-Version'   => TABLASWP_VERSION,
        ];
    }

    /**
     * Muestra un aviso administrativo elegante si la licencia no está activa o se detectó clonación.
     */
    public function renderAdminNotice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen !== null && !str_contains($screen->id, 'tablaswp') && $screen->id !== 'dashboard' && $screen->id !== 'plugins') {
            return;
        }

        $status = $this->getStatus();
        if ($status['valid']) {
            return;
        }

        $messages = [
            'inactive'                   => __('TablasWP requiere una licencia activa para crear o editar tablas, gráficos y Addons.', 'tablaswp'),
            'domain_mismatch'            => __('TablasWP detectó un cambio o clonación de dominio. Reactiva tu licencia para este dominio.', 'tablaswp'),
            'expired'                    => __('Tu licencia de TablasWP ha expirado. Renuévala para restablecer la edición y los módulos Premium.', 'tablaswp'),
            'revoked'                    => __('Esta licencia de TablasWP fue revocada. Contacta con soporte técnico.', 'tablaswp'),
            'revalidation_required'      => __('No se pudo revalidar la licencia de TablasWP en línea. Verifica la conexión o reactívala.', 'tablaswp'),
            'tampered_or_missing_session' => __('La sesión local de licencia de TablasWP requiere verificación. Reactiva tu clave.', 'tablaswp'),
        ];

        $text         = $messages[$status['status']] ?? $messages['inactive'];
        $settings_url = admin_url('admin.php?page=tablaswp-settings');

        printf(
            '<div class="notice notice-warning"><p><strong>TablasWP:</strong> %s <a href="%s">%s</a> | <a href="%s" target="_blank" rel="noopener noreferrer">%s (%s)</a></p></div>',
            esc_html($text),
            esc_url($settings_url),
            esc_html__('Activar licencia', 'tablaswp'),
            esc_url(TABLASWP_SUPPORT_WHATSAPP),
            esc_html__('Soporte WhatsApp', 'tablaswp'),
            esc_html(TABLASWP_SUPPORT_PHONE)
        );
    }

    /**
     * Obtiene la clave de licencia descifrada desde wp_options.
     */
    public function getStoredLicenseKey(): string
    {
        return $this->encryption->decryptOption(self::OPTION_LICENSE_KEY);
    }

    /**
     * Obtiene la URL del servidor de licencias desde configuración (cero hardcoding).
     */
    private function getLicenseApiUrl(): string
    {
        $creds = get_option('tablaswp_credentials', []);
        $url   = '';

        if (is_array($creds) && !empty($creds['license_api_url']) && is_string($creds['license_api_url'])) {
            $raw = $this->encryption->isEncrypted($creds['license_api_url'])
                ? $this->encryption->decrypt($creds['license_api_url'])
                : $creds['license_api_url'];
            $url = esc_url_raw(trim($raw));
        }

        /**
         * Permite inyectar programáticamente la URL del servidor de licencias.
         */
        $filtered = apply_filters('tablaswp_license_api_url', $url);

        return is_string($filtered) ? esc_url_raw(trim($filtered)) : '';
    }

    /**
     * Obtiene el API Key / Supabase Anon Key descifrado si el servidor remoto lo requiere.
     */
    private function getLicenseApiKey(): string
    {
        $creds = get_option('tablaswp_credentials', []);
        if (!is_array($creds) || empty($creds['license_api_anon_key']) || !is_string($creds['license_api_anon_key'])) {
            return '';
        }

        return $this->encryption->isEncrypted($creds['license_api_anon_key'])
            ? $this->encryption->decrypt($creds['license_api_anon_key'])
            : '';
    }

    /**
     * Envía una petición POST JSON autenticada al servidor de licencias.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, code: string, message: string, data: array<string, mixed>}
     */
    private function remoteRequest(string $endpoint, array $payload): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'User-Agent'   => 'TablasWP/' . TABLASWP_VERSION . '; ' . home_url('/'),
        ];

        $api_key = $this->getLicenseApiKey();
        if ($api_key !== '') {
            $headers['apikey']        = $api_key;
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }

        $body = wp_json_encode($payload);
        if ($body === false) {
            return [
                'ok'      => false,
                'code'    => 'encode_error',
                'message' => __('No se pudo serializar la solicitud de licencia.', 'tablaswp'),
                'data'    => [],
            ];
        }

        $response = wp_remote_post($endpoint, [
            'timeout'     => 15,
            'redirection' => 2,
            'sslverify'   => true,
            'headers'     => $headers,
            'body'        => $body,
        ]);

        if (is_wp_error($response)) {
            return [
                'ok'      => false,
                'code'    => 'network_error',
                'message' => __('Error de conexión con el servidor de licencias: ', 'tablaswp') . $response->get_error_message(),
                'data'    => [],
            ];
        }

        $http_code = (int) wp_remote_retrieve_response_code($response);
        $raw_body  = wp_remote_retrieve_body($response);
        $decoded   = json_decode($raw_body, true);

        if ($http_code < 200 || $http_code >= 300 || !is_array($decoded)) {
            return [
                'ok'      => false,
                'code'    => 'http_' . $http_code,
                'message' => is_array($decoded) && isset($decoded['message'])
                    ? sanitize_text_field((string) $decoded['message'])
                    : sprintf(__('Respuesta inesperada del servidor de licencias (HTTP %d).', 'tablaswp'), $http_code),
                'data'    => is_array($decoded) ? $decoded : [],
            ];
        }

        return [
            'ok'      => true,
            'code'    => 'ok',
            'message' => '',
            'data'    => $decoded,
        ];
    }

    /**
     * Almacena localmente un token de sesión firmado con HMAC-SHA256 y cifrado.
     *
     * @param array<string, mixed> $remote_data
     */
    private function storeSignedSession(string $license_key, string $domain, string $domain_hash, array $remote_data): void
    {
        $now      = time();
        $features = is_array($remote_data['features'] ?? null)
            ? array_values(array_intersect(self::FEATURES, array_map('strval', $remote_data['features'])))
            : ['core_crud'];

        if (is_array($remote_data['features'] ?? null) && in_array('*', $remote_data['features'], true)) {
            $features = self::FEATURES;
        }

        $payload = [
            'status'             => 'active',
            'domain'             => $domain,
            'domain_hash'        => $domain_hash,
            'tier'               => sanitize_key((string) ($remote_data['tier'] ?? 'enterprise')),
            'features'           => $features,
            'remote_token'       => sanitize_text_field((string) ($remote_data['session_token'] ?? '')),
            'issued_at'          => $now,
            'expires_at'         => $now + self::SESSION_TTL,
            'grace_until'        => $now + self::SESSION_TTL + self::GRACE_TTL,
            'license_expires_at' => isset($remote_data['expires_at']) ? (int) $remote_data['expires_at'] : 0,
        ];

        $this->persistSignedEnvelope($payload, $license_key);
    }

    /**
     * Almacena una sesión revocada/inválida para deshabilitar elegantemente las funciones protegidas.
     */
    private function storeRevokedSession(string $domain, string $status): void
    {
        $license_key = $this->getStoredLicenseKey();
        $payload     = [
            'status'             => $status,
            'domain'             => $domain,
            'domain_hash'        => $this->computeDomainHash($license_key, $domain),
            'tier'               => 'none',
            'features'           => [],
            'remote_token'       => '',
            'issued_at'          => time(),
            'expires_at'         => 0,
            'grace_until'        => 0,
            'license_expires_at' => 0,
        ];

        $this->persistSignedEnvelope($payload, $license_key);
    }

    /**
     * Firma con HMAC-SHA256 y cifra el sobre de sesión en wp_options.
     *
     * @param array<string, mixed> $payload
     */
    private function persistSignedEnvelope(array $payload, string $license_key): void
    {
        $json      = wp_json_encode($payload);
        if ($json === false) {
            return;
        }

        $signature = hash_hmac('sha256', $json . '|' . $license_key, $this->getSigningSecret());
        $envelope  = wp_json_encode([
            'payload'   => $payload,
            'signature' => $signature,
        ]);

        if ($envelope !== false) {
            $this->encryption->encryptOption(self::OPTION_SESSION, $envelope);
            $this->cached_session = $payload;
        }
    }

    /**
     * Lee, descifra y verifica la firma HMAC-SHA256 de la sesión local.
     *
     * @return array<string, mixed>|null
     */
    private function readSignedSession(): ?array
    {
        if ($this->cached_session !== null) {
            return $this->cached_session;
        }

        $raw = $this->encryption->decryptOption(self::OPTION_SESSION);
        if ($raw === '') {
            return null;
        }

        $envelope = json_decode($raw, true);
        if (
            !is_array($envelope) ||
            !isset($envelope['payload'], $envelope['signature']) ||
            !is_array($envelope['payload']) ||
            !is_string($envelope['signature'])
        ) {
            return null;
        }

        $license_key = $this->getStoredLicenseKey();
        $json        = wp_json_encode($envelope['payload']);
        if ($json === false) {
            return null;
        }

        $expected_sig = hash_hmac('sha256', $json . '|' . $license_key, $this->getSigningSecret());
        if (!hash_equals($expected_sig, $envelope['signature'])) {
            return null;
        }

        $this->cached_session = $envelope['payload'];
        return $this->cached_session;
    }

    /**
     * Deriva el secreto de firma local desde las claves de WordPress.
     */
    private function getSigningSecret(): string
    {
        $auth        = defined('AUTH_KEY') ? (string) AUTH_KEY : '';
        $secure_auth = defined('SECURE_AUTH_KEY') ? (string) SECURE_AUTH_KEY : '';
        $fallback    = ($auth === '' && $secure_auth === '' && function_exists('wp_salt')) ? wp_salt('secure_auth') : '';

        return hash('sha256', 'tablaswp:license:hmac|' . $auth . '|' . $secure_auth . '|' . $fallback, true);
    }
}
