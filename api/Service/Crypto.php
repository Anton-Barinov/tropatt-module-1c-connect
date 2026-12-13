<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Connector\ConnectorCredentialStore;

/**
 * Authenticated encryption for short-lived dialog drafts and inbound payloads.
 * The key is stored once per installation in the core credential store, so a
 * database dump alone does not reveal message text. Decryption failure blocks
 * the operation instead of falling back to plaintext.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';

    public function __construct(private readonly ConnectorCredentialStore $credentials)
    {
    }

    private function key(int $organizationId): string
    {
        $stored = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, 'draft_key');
        if ($stored === null || strlen($stored) < 32) {
            $stored = base64_encode(random_bytes(32));
            $this->credentials->setSecret(ConfigService::MODULE, $organizationId, 'draft_key', $stored);
        }
        $raw = base64_decode($stored, true);
        return is_string($raw) && strlen($raw) >= 32 ? hash('sha256', $raw, true) : hash('sha256', $stored, true);
    }

    public function encrypt(int $organizationId, string $plaintext): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, self::CIPHER, $this->key($organizationId), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            throw new \RuntimeException('ENCRYPTION_FAILED');
        }
        return base64_encode(json_encode(['v' => 1, 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'ct' => base64_encode($cipher)]));
    }

    public function decrypt(int $organizationId, string $payload): ?string
    {
        $decoded = json_decode((string)base64_decode($payload, true), true);
        if (!is_array($decoded) || empty($decoded['iv']) || empty($decoded['tag']) || empty($decoded['ct'])) {
            return null;
        }
        $iv = base64_decode((string)$decoded['iv'], true);
        $tag = base64_decode((string)$decoded['tag'], true);
        $cipher = base64_decode((string)$decoded['ct'], true);
        if (!is_string($iv) || !is_string($tag) || !is_string($cipher)) {
            return null;
        }
        $plain = openssl_decrypt($cipher, self::CIPHER, $this->key($organizationId), OPENSSL_RAW_DATA, $iv, $tag);
        return is_string($plain) ? $plain : null;
    }

    /** HMAC key for inbound dedup digests, independent of the draft key. */
    public function digestKey(int $organizationId): string
    {
        $stored = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, 'inbox_digest_key');
        if ($stored === null || strlen($stored) < 32) {
            $stored = base64_encode(random_bytes(32));
            $this->credentials->setSecret(ConfigService::MODULE, $organizationId, 'inbox_digest_key', $stored);
        }
        $raw = base64_decode($stored, true);
        return is_string($raw) && strlen($raw) >= 32 ? $raw : hash('sha256', $stored, true);
    }

    public function digest(int $organizationId, array $canonical): string
    {
        return hash_hmac('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->digestKey($organizationId), false);
    }

    /**
     * HMAC digest for admin request_id bodies, with a key separate from the
     * inbound payload key. Returns the digest and its version identifier so
     * legacy SHA-256 rows remain readable only until their 24h expiry.
     *
     * @return array{digest:string,kid:string}
     */
    public function requestDigest(int $organizationId, string $serialized): array
    {
        $stored = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, 'request_digest_key');
        if ($stored === null || strlen($stored) < 32) {
            $stored = base64_encode(random_bytes(32));
            $this->credentials->setSecret(ConfigService::MODULE, $organizationId, 'request_digest_key', $stored);
        }
        $raw = base64_decode($stored, true);
        $key = is_string($raw) && strlen($raw) >= 32 ? $raw : hash('sha256', $stored, true);
        return ['digest' => hash_hmac('sha256', $serialized, $key, false), 'kid' => 'v2'];
    }
}
