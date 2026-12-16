<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Module\Crm\OneCConnect\Config\ProfileRegistry;
use PDO;

final class PublicCrmUrl
{
    public function __construct(private readonly PDO $pdo) {}

    public static function normalize(string $input): ?string
    {
        $url = rtrim(trim($input), '/');
        if ($url === '' || strlen($url) > 255 || !ProfileRegistry::isAllowedHttpsOrigin($url)
            || !preg_match('~^https://([a-z0-9.-]+)(?::443)?((?:/[a-z0-9._-]+)*)$~iD', $url, $parts)
            || preg_match('~/(?:\.|\.\.)(?:/|$)~', $parts[2])
            || preg_match('/^[0-9.]+$/', $parts[1])) {
            return null;
        }
        return 'https://' . strtolower($parts[1]) . $parts[2];
    }

    /** Never derive a persistent callback from Host or forwarded headers alone. */
    public static function matchesInstallation(string $url, string $origin, string $host, string $script): bool
    {
        $base = self::normalize($url);
        $origin = self::normalize($origin);
        if ($base === null || $origin === null || parse_url($origin, PHP_URL_PATH) !== null
            || $origin !== self::normalize('https://' . $host)) {
            return false;
        }
        $suffix = str_ends_with($script, '/api/index.php') ? '/api/index.php' : '/index.php';
        return str_ends_with($script, $suffix) && $base === $origin . substr($script, 0, -strlen($suffix));
    }

    public static function environment(): ?string
    {
        return self::normalize((string)getenv('CRM_PUBLIC_URL'));
    }

    public function get(int $org): ?string
    {
        $env = self::environment();
        if ($env !== null || $org <= 0) {
            return $env;
        }
        $stmt = $this->pdo->prepare('SELECT value FROM mod_crm_one_c_connect_runtime_state WHERE state_key = :key');
        $stmt->execute(['key' => 'public_url.' . $org]);
        return self::normalize((string)$stmt->fetchColumn());
    }

    public function save(int $org, ?string $url, ?string $expected): bool
    {
        if ($org <= 0 || self::environment() !== null || ($url !== null && self::normalize($url) !== $url)) {
            return false;
        }
        $params = ['key' => 'public_url.' . $org];
        if ($expected === null) {
            if ($url === null) {
                return false;
            }
            $sql = 'INSERT INTO mod_crm_one_c_connect_runtime_state (state_key, value, updated_at) VALUES (:key, :url, :now)';
        } else {
            $params['old'] = $expected;
            $sql = ($url === null ? 'DELETE FROM mod_crm_one_c_connect_runtime_state'
                : 'UPDATE mod_crm_one_c_connect_runtime_state SET value = :url, updated_at = :now')
                . ' WHERE state_key = :key AND value = :old';
        }
        if ($url !== null) {
            $params += ['url' => $url, 'now' => gmdate('Y-m-d H:i:s')];
        }
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount() === 1;
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }
}
