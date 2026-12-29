<?php
/**
 * Conector de Bases de Datos Externas (MySQL, PostgreSQL y MS SQL Server vía PDO).
 *
 * Lee perfiles de conexión cifrados desde wp_options mediante Encryption
 * (cero credenciales en texto plano o hardcodeadas) y exige Feature Flag `external_db`.
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use PDO;
use RuntimeException;
use TablasWP\Security\Encryption;
use TablasWP\Security\LicenseManager;

if (!defined('ABSPATH')) {
    exit;
}

final class ExternalDbSource extends AbstractDataSource
{
    private Encryption $encryption;
    private LicenseManager $license_manager;

    public function __construct(Encryption $encryption, LicenseManager $license_manager)
    {
        $this->encryption      = $encryption;
        $this->license_manager = $license_manager;
    }

    public function getType(): string
    {
        return 'external_db';
    }

    public function testConnection(array $config): array
    {
        try {
            $pdo = $this->connect($config);
            $pdo->query('SELECT 1');
            return [
                'ok'      => true,
                'message' => __('Conexión exitosa con la base de datos externa.', 'tablaswp'),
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
        $sql = rtrim(trim((string) ($config['query'] ?? '')), ';');
        if ($sql === '' || preg_match('/^\s*SELECT\b/i', $sql) !== 1 || str_contains($sql, ';')) {
            throw new RuntimeException(__('Solo se permiten consultas SELECT de solo lectura en bases de datos externas.', 'tablaswp'));
        }

        if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|EXEC|EXECUTE|GRANT|REVOKE)\b/i', $sql) === 1) {
            throw new RuntimeException(__('Consulta rechazada: contiene comandos de escritura o DDL no permitidos.', 'tablaswp'));
        }

        $pdo  = $this->connect($config);
        $stmt = $pdo->prepare($sql);
        $stmt->execute();

        $limit = isset($context['limit']) && (int) $context['limit'] > 0 ? min(10000, (int) $context['limit']) : 5000;
        $rows  = [];
        $count = 0;

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false && $count < $limit) {
            $rows[] = $row;
            $count++;
        }

        return [
            'columns' => $this->inferColumns($rows),
            'rows'    => $rows,
            'total'   => count($rows),
        ];
    }

    /**
     * Establece una conexión PDO segura (MySQL, PostgreSQL o MS SQL Server).
     *
     * @param array<string, mixed> $config
     */
    private function connect(array $config): PDO
    {
        if (!$this->license_manager->hasFeature('external_db')) {
            throw new RuntimeException(__('Módulo de bases de datos externas bloqueado: licencia inactiva.', 'tablaswp'));
        }

        if (!extension_loaded('pdo')) {
            throw new RuntimeException(__('La extensión PDO de PHP es requerida para conectar bases de datos externas.', 'tablaswp'));
        }

        $profile = $this->resolveProfile((string) ($config['profile_id'] ?? ''));

        $driver   = sanitize_key((string) ($profile['driver'] ?? 'mysql'));
        $host     = trim((string) ($profile['host'] ?? ''));
        $port     = (int) ($profile['port'] ?? $this->defaultPort($driver));
        $database = trim((string) ($profile['database'] ?? ''));
        $username = trim((string) ($profile['username'] ?? ''));
        $password = (string) ($profile['password'] ?? '');

        if ($host === '' || $database === '' || $username === '') {
            throw new RuntimeException(__('Perfil de base de datos externa incompleto. Configúralo en Ajustes de TablasWP.', 'tablaswp'));
        }

        $dsn = match ($driver) {
            'mysql'  => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database),
            'pgsql'  => sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $database),
            'sqlsrv' => sprintf('sqlsrv:Server=%s,%d;Database=%s', $host, $port, $database),
            default  => throw new RuntimeException(sprintf(__('Motor PDO no soportado: %s', 'tablaswp'), $driver)),
        };

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 10,
        ]);
    }

    /**
     * Recupera y descifra el perfil de conexión desde wp_options['tablaswp_credentials'].
     *
     * @return array<string, mixed>
     */
    private function resolveProfile(string $profile_id): array
    {
        $profile_id = sanitize_key($profile_id);
        $creds      = get_option('tablaswp_credentials', []);

        if (
            !is_array($creds) ||
            empty($creds['external_db_profiles']) ||
            !is_array($creds['external_db_profiles']) ||
            !isset($creds['external_db_profiles'][$profile_id]) ||
            !is_array($creds['external_db_profiles'][$profile_id])
        ) {
            throw new RuntimeException(__('Perfil de conexión externa no encontrado.', 'tablaswp'));
        }

        return $this->encryption->decryptArray(
            $creds['external_db_profiles'][$profile_id],
            ['host', 'database', 'username', 'password']
        );
    }

    private function defaultPort(string $driver): int
    {
        return match ($driver) {
            'pgsql'  => 5432,
            'sqlsrv' => 1433,
            default  => 3306,
        };
    }
}
