<?php
/**
 * Cifrado simétrico autenticado AES-256-CBC + HMAC-SHA256 (Encrypt-then-MAC).
 *
 * Protege credenciales externas (Google Sheets, Airtable, Gemini/OpenAI, Supabase,
 * bases de datos externas) antes de almacenarlas en wp_options, derivando claves
 * exclusivamente desde las claves nativas de WordPress (AUTH_KEY / SECURE_AUTH_KEY).
 *
 * @package TablasWP\Security
 */

declare(strict_types=1);

namespace TablasWP\Security;

use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

final class Encryption
{
    private const CIPHER         = 'aes-256-cbc';
    private const PAYLOAD_PREFIX = 'twp_enc_v1:';
    private const MAC_LENGTH     = 32; // SHA-256 raw binary length (256 bits)

    /**
     * Verifica si una cadena ya cuenta con el formato cifrado de TablasWP.
     */
    public function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PAYLOAD_PREFIX);
    }

    /**
     * Cifra un texto plano utilizando AES-256-CBC con IV aleatorio y HMAC-SHA256.
     */
    public function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }

        if (!extension_loaded('openssl')) {
            throw new RuntimeException('La extensión OpenSSL de PHP es obligatoria para TablasWP.');
        }

        [$enc_key, $mac_key] = $this->deriveKeys();

        $iv_length = openssl_cipher_iv_length(self::CIPHER);
        if ($iv_length === false || $iv_length <= 0) {
            throw new RuntimeException('No se pudo determinar la longitud del IV para AES-256-CBC.');
        }

        $iv         = random_bytes($iv_length);
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $enc_key, OPENSSL_RAW_DATA, $iv);

        if ($ciphertext === false) {
            throw new RuntimeException('Error al cifrar los datos con AES-256-CBC.');
        }

        $mac = hash_hmac('sha256', self::PAYLOAD_PREFIX . $iv . $ciphertext, $mac_key, true);

        return self::PAYLOAD_PREFIX . base64_encode($iv . $mac . $ciphertext);
    }

    /**
     * Descifra un payload previamente cifrado por encrypt(), validando primero su integridad HMAC.
     */
    public function decrypt(string $payload): string
    {
        if ($payload === '') {
            return '';
        }

        if (!$this->isEncrypted($payload)) {
            return '';
        }

        if (!extension_loaded('openssl')) {
            return '';
        }

        $encoded = substr($payload, strlen(self::PAYLOAD_PREFIX));
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            return '';
        }

        $iv_length = openssl_cipher_iv_length(self::CIPHER);
        if ($iv_length === false || strlen($decoded) <= ($iv_length + self::MAC_LENGTH)) {
            return '';
        }

        $iv         = substr($decoded, 0, $iv_length);
        $mac        = substr($decoded, $iv_length, self::MAC_LENGTH);
        $ciphertext = substr($decoded, $iv_length + self::MAC_LENGTH);

        try {
            [$enc_key, $mac_key] = $this->deriveKeys();
        } catch (RuntimeException) {
            return '';
        }

        $expected_mac = hash_hmac('sha256', self::PAYLOAD_PREFIX . $iv . $ciphertext, $mac_key, true);
        if (!hash_equals($expected_mac, $mac)) {
            return '';
        }

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $enc_key, OPENSSL_RAW_DATA, $iv);

        return $plaintext === false ? '' : $plaintext;
    }

    /**
     * Almacena una opción cifrada en wp_options con autoload desactivado.
     */
    public function encryptOption(string $option_name, string $plaintext): bool
    {
        $sanitized_key = sanitize_key($option_name);
        if ($sanitized_key === '') {
            return false;
        }

        $value = $plaintext === '' ? '' : $this->encrypt($plaintext);

        return update_option($sanitized_key, $value, false);
    }

    /**
     * Lee y descifra una opción almacenada en wp_options.
     */
    public function decryptOption(string $option_name): string
    {
        $sanitized_key = sanitize_key($option_name);
        if ($sanitized_key === '') {
            return '';
        }

        $stored = get_option($sanitized_key, '');
        if (!is_string($stored) || $stored === '') {
            return '';
        }

        return $this->decrypt($stored);
    }

    /**
     * Cifra selectivamente las claves sensibles dentro de un arreglo de configuración.
     *
     * @param array<string, mixed> $data
     * @param string[]             $sensitive_keys
     * @return array<string, mixed>
     */
    public function encryptArray(array $data, array $sensitive_keys): array
    {
        foreach ($sensitive_keys as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            if (is_string($data[$key]) && $data[$key] !== '' && !$this->isEncrypted($data[$key])) {
                $data[$key] = $this->encrypt($data[$key]);
            }
        }

        return $data;
    }

    /**
     * Descifra selectivamente las claves sensibles dentro de un arreglo de configuración.
     *
     * @param array<string, mixed> $data
     * @param string[]             $sensitive_keys
     * @return array<string, mixed>
     */
    public function decryptArray(array $data, array $sensitive_keys): array
    {
        foreach ($sensitive_keys as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            if (is_string($data[$key]) && $this->isEncrypted($data[$key])) {
                $data[$key] = $this->decrypt($data[$key]);
            }
        }

        return $data;
    }

    /**
     * Deriva dos subclaves independientes de 256 bits (cifrado y MAC) usando HKDF-SHA256
     * a partir de AUTH_KEY y SECURE_AUTH_KEY de WordPress.
     *
     * @return array{0: string, 1: string}
     */
    private function deriveKeys(): array
    {
        $material = $this->getKeyMaterial();

        $enc_key = hash_hkdf('sha256', $material, 32, 'tablaswp:aes-256-cbc:enc');
        $mac_key = hash_hkdf('sha256', $material, 32, 'tablaswp:hmac-sha256:mac');

        return [$enc_key, $mac_key];
    }

    /**
     * Obtiene el material criptográfico maestro exclusivamente desde la instalación de WordPress.
     */
    private function getKeyMaterial(): string
    {
        $parts = [];

        if (defined('AUTH_KEY') && is_string(AUTH_KEY) && AUTH_KEY !== '') {
            $parts[] = AUTH_KEY;
        }

        if (defined('SECURE_AUTH_KEY') && is_string(SECURE_AUTH_KEY) && SECURE_AUTH_KEY !== '') {
            $parts[] = SECURE_AUTH_KEY;
        }

        if (defined('AUTH_SALT') && is_string(AUTH_SALT) && AUTH_SALT !== '') {
            $parts[] = AUTH_SALT;
        }

        if (defined('SECURE_AUTH_SALT') && is_string(SECURE_AUTH_SALT) && SECURE_AUTH_SALT !== '') {
            $parts[] = SECURE_AUTH_SALT;
        }

        if ($parts === [] && function_exists('wp_salt')) {
            $parts[] = wp_salt('auth');
            $parts[] = wp_salt('secure_auth');
        }

        $joined = implode('|', array_filter($parts, static fn(string $v): bool => $v !== ''));
        if (strlen($joined) < 32) {
            throw new RuntimeException('Claves de seguridad de WordPress (AUTH_KEY / SECURE_AUTH_KEY) no configuradas.');
        }

        return hash('sha256', $joined, true);
    }
}
