<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Config;

/**
 * Closed registry of 1C-Connect servers.
 *
 * The administrator never types a URL: the connection form only picks a
 * profile id from this list. Cloud endpoints are fixed by the provider; a
 * self-hosted installation is added by the server owner in a private file
 * outside the public module tree, together with an explicit capability list
 * and quota. Anything not present here is unreachable.
 */
final class ProfileRegistry
{
    /** @var array<string,array<string,mixed>>|null */
    private static ?array $profiles = null;

    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        if (self::$profiles !== null) {
            return self::$profiles;
        }
        $profiles = [
            'cloud_ru' => [
                'id' => 'cloud_ru',
                'region' => 'ru',
                'kind' => 'cloud',
                'transport' => 'rest',
                'label' => '1С-Коннект · облако (Россия)',
                'api_base' => 'https://push.1c-connect.com',
                'file_base' => 'https://filetransfer.1c-connect.com',
                'file_path_prefix' => '/partner/api/v1/download/service/',
                'file_auth' => 'basic',
                'instance_id' => 'cloud_ru',
                'capabilities' => self::cloudCapabilities(),
                'quota' => ['per_second' => 20, 'per_minute' => 600, 'per_hour' => 9000],
            ],
            'cloud_eu' => [
                'id' => 'cloud_eu',
                'region' => 'eu',
                'kind' => 'cloud',
                'transport' => 'rest',
                'label' => '1С-Коннект · облако (Европа)',
                'api_base' => 'https://eu-push.1c-connect.com',
                'file_base' => 'https://filetransfer.1c-connect.com',
                'file_path_prefix' => '/partner/api/v1/download/service/',
                'file_auth' => 'basic',
                'instance_id' => 'cloud_eu',
                'capabilities' => self::cloudCapabilities(),
                'quota' => ['per_second' => 20, 'per_minute' => 600, 'per_hour' => 9000],
            ],
        ];

        foreach (self::localProfiles() as $profile) {
            $profiles[$profile['id']] = $profile;
        }

        self::$profiles = $profiles;

        return $profiles;
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** @return array<int,array<string,mixed>> */
    public static function publicList(): array
    {
        $out = [];
        foreach (self::all() as $profile) {
            $out[] = [
                // `id` is stripped from public API payloads by the core
                // sensitive-key filter, so the profile key has an explicit name.
                'profile_id' => $profile['id'],
                'label' => $profile['label'],
                'region' => $profile['region'],
                'kind' => $profile['kind'],
                'transport' => (string)($profile['transport'] ?? 'rest'),
                'api_base' => (string)($profile['api_base'] ?? ''),
                'file_base' => (string)($profile['file_base'] ?? ''),
                'file_path_prefix' => (string)($profile['file_path_prefix'] ?? '/partner/api/v1/download/service/'),
                'file_auth' => (string)($profile['file_auth'] ?? 'none'),
                'capabilities' => $profile['capabilities'],
                'quota' => $profile['quota'] ?? ['per_second' => 20, 'per_minute' => 600, 'per_hour' => 9000],
            ];
        }

        return $out;
    }

    public static function reset(): void
    {
        self::$profiles = null;
    }

    /** @return array<string,bool> */
    public static function cloudCapabilities(): array
    {
        return [
            'api' => true,
            'line' => true,
            'subscribers' => true,
            'employee' => true,
            'competences' => true,
            'subscriptions' => true,
            'treatment' => true,
            'send_notify' => true,
            'send_reply' => true,
            'hook' => true,
            'keyboard' => true,
            'file_download' => true,
            'email_lookup' => true,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private static function localProfiles(): array
    {
        $file = trim((string)(getenv('TROPATT_1C_CONNECT_PROFILES_FILE') ?: ''));
        if ($file === '') {
            $candidate = dirname(__DIR__, 4) . '/api/config/1c-connect-profiles.local.php';
            if (is_file($candidate) && !is_link($candidate)) {
                $file = $candidate;
            }
        }
        if ($file === '' || !is_file($file) || is_link($file)) {
            return [];
        }
        $real = realpath($file);
        $root = realpath(dirname(__DIR__, 4));
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return [];
        }
        $data = require $real;
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $profile) {
            if (!is_array($profile)) {
                continue;
            }
            $id = trim((string)($profile['id'] ?? ''));
            $base = rtrim(trim((string)($profile['api_base'] ?? '')), '/');
            if (preg_match('/^[a-z0-9_\-]{2,64}$/', $id) !== 1 || $id === 'cloud_ru' || $id === 'cloud_eu') {
                continue;
            }
            if (!self::isAllowedHttpsOrigin($base)) {
                continue;
            }
            $caps = is_array($profile['capabilities'] ?? null) ? $profile['capabilities'] : [];
            $capabilities = [];
            foreach (self::cloudCapabilities() as $key => $default) {
                $capabilities[$key] = isset($caps[$key]) ? (bool)$caps[$key] : $default;
            }
            $fileBase = rtrim(trim((string)($profile['file_base'] ?? '')), '/');
            if ($fileBase !== '' && !self::isAllowedHttpsOrigin($fileBase)) {
                $fileBase = '';
            }
            $out[] = [
                'id' => $id,
                'region' => in_array(($profile['region'] ?? ''), ['ru', 'eu', 'other'], true) ? (string)$profile['region'] : 'other',
                'kind' => 'local',
                'transport' => in_array(($profile['transport'] ?? ''), ['rest', 'soap_partner'], true)
                    ? (string)$profile['transport'] : 'rest',
                'label' => mb_substr(trim((string)($profile['label'] ?? $id)), 0, 120, 'UTF-8'),
                'api_base' => $base,
                'file_base' => $fileBase,
                'file_path_prefix' => mb_substr(trim((string)($profile['file_path_prefix'] ?? '/partner/api/v1/download/service/')), 0, 200, 'UTF-8'),
                'file_auth' => in_array(($profile['file_auth'] ?? ''), ['basic', 'none'], true) ? (string)$profile['file_auth'] : 'none',
                'instance_id' => mb_substr(trim((string)($profile['instance_id'] ?? $id)), 0, 64, 'UTF-8'),
                'capabilities' => $capabilities,
                'quota' => [
                    'per_second' => max(1, (int)($profile['quota']['per_second'] ?? 20)),
                    'per_minute' => max(1, (int)($profile['quota']['per_minute'] ?? 600)),
                    'per_hour' => max(1, (int)($profile['quota']['per_hour'] ?? 9000)),
                ],
            ];
        }

        return $out;
    }

    /**
     * Resolve the profile attached to a stored config row. A custom profile is
     * stored as a normalized JSON document next to the connection; built-in
     * and local profiles come from the registry.
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>|null
     */
    public static function fromConfig(array $config): ?array
    {
        $profileId = (string)($config['profile_id'] ?? '');
        if ($profileId === 'custom') {
            $raw = $config['custom_profile'] ?? null;
            if (is_string($raw)) {
                $raw = $raw === '' ? null : json_decode($raw, true);
            }
            return is_array($raw) ? self::normalizeCustom($raw) : null;
        }
        return self::get($profileId);
    }

    /**
     * Validate and normalize a workspace-owned custom server profile. The API
     * endpoint is restricted to a public HTTPS origin with no credentials,
     * query string, fragment or non-standard port.
     *
     * @return array<string,mixed>|null
     */
    public static function normalizeCustom(mixed $input): ?array
    {
        if (!is_array($input)) {
            return null;
        }
        $label = trim((string)($input['label'] ?? ''));
        if ($label === '') {
            $label = '1С-Коннект · свой сервер';
        }
        if (mb_strlen($label, 'UTF-8') > 120) {
            $label = mb_substr($label, 0, 120, 'UTF-8');
        }
        $transport = (string)($input['transport'] ?? 'rest');
        if (!in_array($transport, ['rest', 'soap_partner'], true)) {
            return null;
        }
        $apiBase = rtrim(trim((string)($input['api_base'] ?? '')), '/');
        // Support the address shown in the provider's API settings (?wsdl).
        // It is the WSDL link for the same SOAP endpoint, never a REST query.
        if ($transport === 'soap_partner' && $apiBase !== '') {
            $parts = parse_url($apiBase);
            $query = is_array($parts) ? (string)($parts['query'] ?? '') : '';
            if (in_array(strtolower($query), ['wsdl', 'singlewsdl'], true)) {
                $apiBase = preg_replace('/\?(?:wsdl|singleWsdl)$/i', '', $apiBase) ?? $apiBase;
            }
        }
        if ($apiBase === '' || !self::isAllowedHttpsOrigin($apiBase)) {
            return null;
        }
        $region = (string)($input['region'] ?? 'other');
        if (!in_array($region, ['ru', 'eu', 'other'], true)) {
            $region = 'other';
        }
        $defaults = self::customCapabilities($transport);
        $caps = is_array($input['capabilities'] ?? null) ? $input['capabilities'] : [];
        $capabilities = [];
        foreach ($defaults as $key => $default) {
            $capabilities[$key] = array_key_exists($key, $caps) ? (bool)$caps[$key] : $default;
        }
        if ($transport === 'soap_partner') {
            foreach (['send_reply', 'hook', 'keyboard', 'file_download', 'subscriptions'] as $disabled) {
                $capabilities[$disabled] = false;
            }
            $capabilities['api'] = true;
            $capabilities['line'] = true;
            $capabilities['employee'] = true;
            $capabilities['competences'] = true;
            $capabilities['treatment'] = true;
            $capabilities['send_notify'] = true;
        }
        $fileBase = rtrim(trim((string)($input['file_base'] ?? '')), '/');
        if ($fileBase !== '' && !self::isAllowedHttpsOrigin($fileBase)) {
            return null;
        }
        $filePathPrefix = trim((string)($input['file_path_prefix'] ?? '/partner/api/v1/download/service/'));
        if ($filePathPrefix === '') {
            $filePathPrefix = '/partner/api/v1/download/service/';
        }
        if (!str_starts_with($filePathPrefix, '/') || str_contains($filePathPrefix, '..')
            || preg_match('/^[A-Za-z0-9_\-.\/]{1,200}$/', $filePathPrefix) !== 1) {
            return null;
        }
        $fileAuth = (string)($input['file_auth'] ?? 'none');
        if (!in_array($fileAuth, ['basic', 'none'], true)) {
            $fileAuth = 'none';
        }
        $quotaInput = is_array($input['quota'] ?? null) ? $input['quota'] : [];
        $quotaDefaults = $transport === 'soap_partner'
            ? ['per_second' => 10, 'per_minute' => 60, 'per_hour' => 100]
            : ['per_second' => 20, 'per_minute' => 600, 'per_hour' => 9000];
        $quota = [];
        foreach (['per_second', 'per_minute', 'per_hour'] as $key) {
            $value = (int)($quotaInput[$key] ?? $quotaDefaults[$key]);
            $quota[$key] = max(1, min(100000, $value));
        }
        return [
            'id' => 'custom',
            'region' => $region,
            'kind' => 'custom',
            'transport' => $transport,
            'label' => $label,
            'api_base' => $apiBase,
            'file_base' => $fileBase,
            'file_path_prefix' => $filePathPrefix,
            'file_auth' => $fileAuth,
            'instance_id' => 'custom_' . substr(hash('sha256', $apiBase . '|' . $transport), 0, 12),
            'capabilities' => $capabilities,
            'quota' => $quota,
        ];
    }

    /** @return array<string,bool> */
    public static function customCapabilities(string $transport = 'rest'): array
    {
        if ($transport === 'soap_partner') {
            return [
                'api' => true,
                'line' => true,
                'subscribers' => false,
                'employee' => true,
                'competences' => true,
                'subscriptions' => false,
                'treatment' => true,
                'send_notify' => true,
                'send_reply' => false,
                'hook' => false,
                'keyboard' => false,
                'file_download' => false,
                'email_lookup' => true,
            ];
        }
        $caps = self::cloudCapabilities();
        $caps['email_lookup'] = true;
        return $caps;
    }

    public static function isAllowedHttpsOrigin(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        if (strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false || $host === 'localhost' || str_ends_with($host, '.local')) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        if (isset($parts['port']) && (int)$parts['port'] !== 443) {
            return false;
        }

        return preg_match('/^[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)+$/', $host) === 1;
    }
}
