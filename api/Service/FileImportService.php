<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Api\System\Library\Container;
use Api\System\Library\Connector\ConnectorCredentialStore;
use Module\Crm\OneCConnect\Config\ProfileRegistry;
use Module\Crm\OneCConnect\Http\CurlFileFetcher;
use Module\Crm\OneCConnect\Http\FileFetcherInterface;
use Module\Crm\OneCConnect\Repository\ConfigRepository;
use PDO;

/**
 * File descriptor reservation and streaming import for the task card.
 *
 * A file is only accepted when the selected server profile has a confirmed
 * file node. The URL must match the configured origin and documented path
 * exactly; redirects, other schemes and arbitrary hosts are rejected. The
 * download is streamed to a private temporary file with a hard byte limit and
 * then registered through the core FileService (which repeats MIME, extension,
 * quarantine and ACL checks).
 */
final class FileImportService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Container $container,
        private readonly ConfigRepository $configs,
        private readonly Crypto $crypto,
        private readonly ConnectorCredentialStore $credentials,
        private readonly ?FileFetcherInterface $fetcher = null,
        private readonly ?ModuleLogService $log = null
    ) {
    }

    private function journal(): ModuleLogService
    {
        return $this->log ?? ModuleLogService::shared();
    }

    /** @return array{available:bool,reason:?string,limits:array} */
    public function availability(int $organizationId, array $config): array
    {
        $profile = ProfileRegistry::fromConfig($config);
        $files = $this->fileSettings($config);
        if ($profile === null || empty($profile['capabilities']['file_download']) || empty($profile['file_base'])) {
            return ['available' => false, 'reason' => 'file_download_profile_unverified', 'limits' => $files];
        }
        if (empty($files['enabled'])) {
            return ['available' => false, 'reason' => 'file_import_disabled', 'limits' => $files];
        }
        return ['available' => true, 'reason' => null, 'limits' => $files];
    }

    /**
     * Reserve one inbound file descriptor. A repeated file_id in the same
     * dialog/generation is a duplicate and does not consume another slot.
     *
     * @param array<string,mixed> $file
     * @return array{ok:bool,error?:string,duplicate?:bool,id?:int}
     */
    public function reserve(
        int $organizationId,
        int $dialogId,
        int $generation,
        array $file,
        ?string $taskPublicId,
        ?int $inboxId,
        array $config
    ): array {
        $availability = $this->availability($organizationId, $config);
        if (!$availability['available']) {
            $this->journal()->debug('file.rejected', 'Файл не принят', ['reason' => (string)$availability['reason']], $organizationId);
            return ['ok' => false, 'error' => (string)$availability['reason']];
        }
        $fileId = strtolower(trim((string)($file['file_id'] ?? '')));
        $name = trim((string)($file['file_name'] ?? ''));
        $rawSize = $file['file_size'] ?? null;
        $sizeValid = is_int($rawSize) || (is_string($rawSize) && ctype_digit(trim($rawSize)));
        $size = $sizeValid ? (int)$rawSize : 0;
        $url = trim((string)($file['url'] ?? ''));
        if (!$this->uuid($fileId) || $name === '' || !$sizeValid || $size <= 0 || $url === '') {
            $this->journal()->warning('file.rejected', 'Файл не принят', ['reason' => 'invalid_descriptor'], $organizationId);
            return ['ok' => false, 'error' => 'invalid_descriptor'];
        }
        $profile = ProfileRegistry::fromConfig($config);
        if ($profile === null || !$this->urlAllowed($url, $profile, $fileId)) {
            $this->journal()->warning('file.rejected', 'Файл не принят', ['reason' => 'file_url_rejected', 'file_id' => $fileId], $organizationId);
            return ['ok' => false, 'error' => 'file_url_rejected'];
        }
        $limits = $availability['limits'];
        if (($limits['mode'] ?? 'compatible') === 'selected' && !$this->typeAllowed($name, $limits)) {
            $this->journal()->warning('file.rejected', 'Файл не принят', ['reason' => 'file_type_forbidden', 'file_id' => $fileId], $organizationId);
            return ['ok' => false, 'error' => 'file_type_forbidden'];
        }
        $maxPerFile = $this->maxPerFile($limits);
        if ($size > $maxPerFile) {
            $this->journal()->warning('file.rejected', 'Файл не принят', ['reason' => 'file_too_large', 'file_id' => $fileId, 'size_bytes' => $size], $organizationId);
            return ['ok' => false, 'error' => 'file_too_large'];
        }
        $existing = $this->pdo->prepare('SELECT id FROM mod_crm_one_c_connect_imports
            WHERE organization_id = :org AND dialog_id = :dialog AND generation = :generation AND file_id = :file LIMIT 1');
        $existing->execute(['org' => $organizationId, 'dialog' => $dialogId, 'generation' => $generation, 'file' => $fileId]);
        $existingId = (int)($existing->fetchColumn() ?: 0);
        if ($existingId > 0) {
            return ['ok' => true, 'duplicate' => true, 'id' => $existingId];
        }
        $countStmt = $this->pdo->prepare("SELECT COUNT(*), COALESCE(SUM(size_bytes),0) FROM mod_crm_one_c_connect_imports
            WHERE organization_id = :org AND dialog_id = :dialog AND generation = :generation AND state IN ('reserved','downloading','done')");
        $countStmt->execute(['org' => $organizationId, 'dialog' => $dialogId, 'generation' => $generation]);
        [$count, $bytes] = $countStmt->fetch(PDO::FETCH_NUM);
        if ((int)$count >= max(1, (int)$limits['count'])) {
            $this->journal()->warning('file.rejected', 'Файл не принят', ['reason' => 'file_count_exceeded', 'file_id' => $fileId], $organizationId);
            return ['ok' => false, 'error' => 'file_count_exceeded'];
        }
        $totalBudget = $this->totalBudget($limits);
        if ((int)$bytes + $size > $totalBudget) {
            $this->journal()->warning('file.rejected', 'Файл не принят', ['reason' => 'file_budget_exceeded', 'file_id' => $fileId], $organizationId);
            return ['ok' => false, 'error' => 'file_budget_exceeded'];
        }
        $descriptor = $this->crypto->encrypt($organizationId, json_encode([
            'file_id' => $fileId,
            'file_name' => mb_substr($name, 0, 180, 'UTF-8'),
            'file_size' => $size,
            'url' => $url,
            'comment' => isset($file['comment']) ? mb_substr((string)$file['comment'], 0, 500, 'UTF-8') : null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        $now = gmdate('Y-m-d H:i:s');
        try {
            $insert = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_imports
                (organization_id, dialog_id, generation, file_id, inbox_id, encrypted_descriptor, size_bytes,
                 task_public_id, reservation_id, state, attempts, available_at, created_at, updated_at)
                VALUES (:org, :dialog, :generation, :file, :inbox, :descriptor, :size, :task,
                        :reservation, :state, 0, :available, :created, :updated)');
            $insert->execute([
                'org' => $organizationId,
                'dialog' => $dialogId,
                'generation' => $generation,
                'file' => $fileId,
                'inbox' => $inboxId,
                'descriptor' => $descriptor,
                'size' => $size,
                'task' => $taskPublicId,
                'reservation' => 'imp_' . bin2hex(random_bytes(8)),
                'state' => 'reserved',
                'available' => $now,
                'created' => $now,
                'updated' => $now,
            ]);
            $importId = (int)$this->pdo->lastInsertId();
            $this->journal()->info('file.reserved', 'Файл из чата принят в обработку', [
                'file_id' => $fileId,
                'import_id' => $importId,
                'size_bytes' => $size,
                'task_public_id' => $taskPublicId,
            ], $organizationId);
            return ['ok' => true, 'id' => $importId];
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                return ['ok' => true, 'duplicate' => true, 'id' => $existingId];
            }
            throw $e;
        }
    }

    /**
     * Download reserved files and attach them to the task.
     *
     * @return array{attached:int,failed:int,duplicates:int,errors:array<int,string>,files:array<int,string>}
     */
    public function processForTask(
        int $organizationId,
        int $dialogId,
        string $taskPublicId,
        int $uploaderUserId,
        array $actor,
        array $config,
        ?int $generation = null
    ): array {
        $result = ['attached' => 0, 'failed' => 0, 'deferred' => 0, 'duplicates' => 0, 'errors' => [], 'files' => []];
        $availability = $this->availability($organizationId, $config);
        if (!$availability['available']) {
            return $result;
        }
        $sql = "SELECT * FROM mod_crm_one_c_connect_imports
            WHERE organization_id = :org AND dialog_id = :dialog AND state = 'reserved' AND available_at <= :now
              AND (task_public_id IS NULL OR task_public_id = :task)";
        $params = ['org' => $organizationId, 'dialog' => $dialogId, 'task' => $taskPublicId, 'now' => gmdate('Y-m-d H:i:s')];
        if ($generation !== null) {
            $sql .= ' AND generation = :generation';
            $params['generation'] = $generation;
        }
        $sql .= ' ORDER BY id ASC LIMIT 20';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $profile = ProfileRegistry::fromConfig($config);
        $password = $this->credentials->getSecret(ConfigService::MODULE, $organizationId, ConfigService::PASSWORD_KEY);
        $auth = $password !== null && (string)($profile['file_auth'] ?? '') === 'basic'
            ? 'Basic ' . base64_encode((string)$config['login'] . ':' . $password)
            : '';
        $fetcher = $this->fetcher ?? new CurlFileFetcher($this->tempDir());
        $fileService = $this->container->get('service.file');
        foreach ($rows as $row) {
            $importId = (int)$row['id'];
            $claim = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_imports SET state = 'downloading', claim_token = :token,
                claim_until = :until, updated_at = :now WHERE id = :id AND state = 'reserved'");
            $token = bin2hex(random_bytes(16));
            $claim->execute([
                'token' => $token,
                'until' => gmdate('Y-m-d H:i:s', time() + 30),
                'now' => gmdate('Y-m-d H:i:s'),
                'id' => $importId,
            ]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $this->pdo->prepare('UPDATE mod_crm_one_c_connect_imports SET task_public_id = :task WHERE id = :id')
                ->execute(['task' => $taskPublicId, 'id' => $importId]);
            $descriptor = json_decode($this->crypto->decrypt($organizationId, (string)$row['encrypted_descriptor']) ?? '', true);
            if (!is_array($descriptor) || !is_array($profile)) {
                $this->fail($importId, 'descriptor_invalid');
                $result['failed']++;
                continue;
            }
            if (!$this->urlAllowed((string)$descriptor['url'], $profile, (string)($descriptor['file_id'] ?? ''))) {
                $this->fail($importId, 'file_url_rejected');
                $result['failed']++;
                continue;
            }
            $maxBytes = min($this->maxPerFile($availability['limits']), max(1, (int)$descriptor['file_size']));
            $download = $fetcher->fetch((string)$descriptor['url'], $auth, $maxBytes, 3, 15);
            if (empty($download['ok'])) {
                $error = (string)($download['error'] ?? 'download_failed');
                if ($error === 'rate_limited') {
                    // The file node quota is shared by every dialog. Keep the
                    // reservation and retry after the advertised window instead
                    // of burning it or hammering the provider.
                    $this->defer($importId, 'rate_limited', 60);
                    $result['deferred']++;
                    $result['errors'][] = 'rate_limited';
                    continue;
                }
                $this->fail($importId, $error);
                $result['failed']++;
                $result['errors'][] = $error;
                continue;
            }
            $temp = (string)$download['path'];
            try {
                if ((int)$download['size'] !== (int)$descriptor['file_size']) {
                    throw new \RuntimeException('file_size_mismatch');
                }
                $contentCheck = $this->validateContent($temp, (string)$descriptor['file_name']);
                if ($contentCheck !== null) {
                    throw new \RuntimeException($contentCheck);
                }
                $file = $fileService->createFromPath([
                    'entity_type' => 'task',
                    'entity_public_id' => $taskPublicId,
                ], $temp, (string)$descriptor['file_name'], (int)$descriptor['file_size'], '', $uploaderUserId, $actor);
                $done = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_imports
                    SET state = 'done', file_public_id = :file_public, sha256 = :sha, attempts = attempts + 1,
                        claim_token = NULL, claim_until = NULL, reason = NULL, encrypted_descriptor = NULL, updated_at = :now
                    WHERE id = :id");
                $done->execute([
                    'file_public' => (string)($file['public_id'] ?? ''),
                    'sha' => (string)$download['sha256'],
                    'now' => gmdate('Y-m-d H:i:s'),
                    'id' => $importId,
                ]);
                $result['attached']++;
                $result['files'][] = (string)($file['public_id'] ?? '');
            } catch (\Throwable $e) {
                $reason = match ($e->getMessage()) {
                    'FILE_TYPE_FORBIDDEN' => 'file_type_forbidden',
                    'file_type_mismatch' => 'file_type_mismatch',
                    'file_type_unverified' => 'file_type_unverified',
                    default => 'file_registration_failed',
                };
                $this->fail($importId, $reason);
                $result['failed']++;
                $result['errors'][] = $reason;
            } finally {
                @unlink($temp);
            }
        }
        if ($result['attached'] > 0 || $result['failed'] > 0 || $result['deferred'] > 0) {
            $logContext = [
                'task_public_id' => $taskPublicId,
                'attached' => $result['attached'],
                'failed' => $result['failed'],
                'deferred' => $result['deferred'],
                'duplicates' => $result['duplicates'],
                'errors' => array_values(array_unique($result['errors'])),
            ];
            if ($result['failed'] > 0) {
                $this->journal()->warning('files.processed', 'Обработка файлов завершена с ошибками', $logContext, $organizationId);
            } else {
                $this->journal()->info('files.processed', 'Файлы прикреплены к задаче', $logContext, $organizationId);
            }
        }
        return $result;
    }

    public function countForGeneration(int $organizationId, int $dialogId, int $generation): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM mod_crm_one_c_connect_imports
            WHERE organization_id = :org AND dialog_id = :dialog AND generation = :generation
              AND state IN ('reserved','downloading','done')");
        $stmt->execute(['org' => $organizationId, 'dialog' => $dialogId, 'generation' => $generation]);
        return (int)$stmt->fetchColumn();
    }

    /** @return array<int,array<string,mixed>> */
    public function pendingForDialog(int $organizationId, int $dialogId): array
    {
        $stmt = $this->pdo->prepare("SELECT id, file_id, size_bytes, task_public_id, state, reason
            FROM mod_crm_one_c_connect_imports WHERE organization_id = :org AND dialog_id = :dialog ORDER BY id ASC");
        $stmt->execute(['org' => $organizationId, 'dialog' => $dialogId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function summaryText(string $taskKey, array $result): string
    {
        $attached = (int)$result['attached'];
        $failed = (int)$result['failed'];
        if ($attached === 0 && $failed === 0) {
            return '';
        }
        if ($failed === 0) {
            return 'К ' . $taskKey . ' прикреплено ' . $attached . ' из ' . $attached . '.';
        }
        $reason = in_array('file_type_forbidden', $result['errors'], true) || in_array('file_type_unverified', $result['errors'], true)
            ? 'Один файл запрещён по типу.'
            : (in_array('file_type_mismatch', $result['errors'], true)
                ? 'Один файл не совпал по расширению и содержимому.'
                : (in_array('file_too_large', $result['errors'], true) ? 'Один файл превышает лимит.' : 'Один файл не удалось проверить.'));
        return 'К ' . $taskKey . ' прикреплено ' . $attached . ' из ' . ($attached + $failed) . '. ' . $reason . ' Добавьте его в CRM после исправления.';
    }

    /** @param array<string,mixed> $limits */
    private function maxPerFile(array $limits): int
    {
        $serviceMax = (int)$this->container->get('service.file')->getMaxUploadSizeBytes();
        $configured = isset($limits['max_bytes']) && $limits['max_bytes'] !== null ? (int)$limits['max_bytes'] : $serviceMax;
        return max(1, min($serviceMax, $configured));
    }

    /** @param array<string,mixed> $limits */
    private function totalBudget(array $limits): int
    {
        $maxPerFile = $this->maxPerFile($limits);
        $configured = $limits['total_bytes'] ?? null;
        if ($configured === null) {
            return max($maxPerFile, 100 * 1048576);
        }
        return max(1, (int)$configured);
    }

    /** @param array<string,mixed> $limits */
    private function typeAllowed(string $name, array $limits): bool
    {
        $types = isset($limits['types']) && is_array($limits['types']) ? $limits['types'] : [];
        $extension = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        return $extension !== '' && in_array($extension, array_map('strval', $types), true);
    }

    private function tempDir(): string
    {
        try {
            $config = $this->container->get('config');
            if (is_object($config) && method_exists($config, 'get')) {
                $tmp = trim((string)$config->get('default.storage.temp', ''));
                if ($tmp !== '') {
                    return $tmp;
                }
                $base = trim((string)$config->get('default.storage.base', ''));
                if ($base !== '') {
                    return rtrim($base, '/') . '/temp';
                }
            }
        } catch (\Throwable) {
        }
        return rtrim(sys_get_temp_dir(), '/') . '/tropatt-onec';
    }

    /** Cancel unattached reservations after cancel/menu/mode switch/expiry. */
    public function cancelUnattachedForDialog(int $organizationId, int $dialogId, string $reason = 'dialog_reset'): int
    {
        $stmt = $this->pdo->prepare("UPDATE mod_crm_one_c_connect_imports
            SET state = 'cancelled', reason = :reason, encrypted_descriptor = NULL,
                claim_token = NULL, claim_until = NULL, updated_at = :now
            WHERE organization_id = :org AND dialog_id = :dialog AND task_public_id IS NULL
              AND state IN ('reserved', 'downloading')");
        $stmt->execute([
            'reason' => mb_substr($reason, 0, 64, 'UTF-8'),
            'now' => gmdate('Y-m-d H:i:s'),
            'org' => $organizationId,
            'dialog' => $dialogId,
        ]);
        return $stmt->rowCount();
    }

    /** @return array<string,mixed> */
    private function fileSettings(array $config): array
    {
        $settings = json_decode((string)($config['files'] ?? ''), true);
        return array_merge(ConfigService::menuDefaults()['files'], is_array($settings) ? $settings : []);
    }

    private function defer(int $importId, string $reason, int $delaySeconds): void
    {
        $this->pdo->prepare("UPDATE mod_crm_one_c_connect_imports
            SET state = 'reserved', reason = :reason, attempts = attempts + 1, available_at = :available,
                claim_token = NULL, claim_until = NULL, updated_at = :now
            WHERE id = :id")->execute([
                'reason' => mb_substr($reason, 0, 64, 'UTF-8'),
                'available' => gmdate('Y-m-d H:i:s', time() + max(1, $delaySeconds)),
                'now' => gmdate('Y-m-d H:i:s'),
                'id' => $importId,
            ]);
    }

    private function fail(int $importId, string $reason): void
    {
        $this->pdo->prepare("UPDATE mod_crm_one_c_connect_imports
            SET state = 'failed', reason = :reason, attempts = attempts + 1,
                claim_token = NULL, claim_until = NULL, encrypted_descriptor = NULL, updated_at = :now
            WHERE id = :id")->execute([
                'reason' => mb_substr($reason, 0, 64, 'UTF-8'),
                'now' => gmdate('Y-m-d H:i:s'),
                'id' => $importId,
            ]);
    }

    /** @param array<string,mixed> $profile */
    public function urlAllowed(string $url, array $profile, ?string $expectedFileId = null): bool
    {
        $base = rtrim((string)($profile['file_base'] ?? ''), '/');
        $prefix = (string)($profile['file_path_prefix'] ?? '/partner/api/v1/download/service/');
        if ($base === '' || !ProfileRegistry::isAllowedHttpsOrigin($base)) {
            return false;
        }
        $baseParts = parse_url($base);
        $parts = parse_url($url);
        if (!is_array($baseParts) || !is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string)($parts['host'] ?? '')) !== strtolower((string)$baseParts['host'])
            || (isset($parts['port']) && (int)$parts['port'] !== 443)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $path = (string)($parts['path'] ?? '');
        if (!str_starts_with($path, $prefix)) {
            return false;
        }
        $tail = substr($path, strlen($prefix));
        if (!$this->uuid($tail)) {
            return false;
        }
        if ($expectedFileId !== null && $expectedFileId !== '' && !hash_equals(strtolower(trim($expectedFileId)), strtolower($tail))) {
            return false;
        }
        return true;
    }

    /**
     * Extension/signature check independent of the untrusted HTTP
     * Content-Type. Unknown formats are rejected rather than guessed.
     */
    private function validateContent(string $path, string $name): ?string
    {
        $extension = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        $allowed = [
            'png' => ['image/png'],
            'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'],
            'gif' => ['image/gif'], 'webp' => ['image/webp'], 'heic' => ['image/heic', 'image/heif'],
            'pdf' => ['application/pdf'],
            'txt' => ['text/plain'], 'csv' => ['text/plain', 'text/csv', 'text/x-csv'],
            'rtf' => ['text/rtf', 'application/rtf'],
            'doc' => ['application/msword'],
            'xls' => ['application/vnd.ms-excel'],
            'ppt' => ['application/vnd.ms-powerpoint'],
            'docx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xlsx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'pptx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'odt' => ['application/zip', 'application/vnd.oasis.opendocument.text'],
            'ods' => ['application/zip', 'application/vnd.oasis.opendocument.spreadsheet'],
            'zip' => ['application/zip'],
            '7z' => ['application/x-7z-compressed'],
            'rar' => ['application/x-rar', 'application/vnd.rar'],
        ];
        if ($extension === '' || !isset($allowed[$extension])) {
            return 'file_type_unverified';
        }
        if (!class_exists('finfo')) {
            return 'file_type_unverified';
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = strtolower(trim((string)$finfo->file($path)));
        if ($detected === '') {
            return 'file_type_unverified';
        }
        foreach ($allowed[$extension] as $expected) {
            if ($detected === $expected) {
                return null;
            }
        }
        return 'file_type_mismatch';
    }

    private function uuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', strtolower(trim($value))) === 1;
    }
}
