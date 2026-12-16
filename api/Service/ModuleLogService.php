<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

/**
 * File-backed module journal with size rotation.
 *
 * The journal is private to the module storage and never contains credentials,
 * tokens or message bodies: context keys that look like secrets or message
 * content are redacted before a line is written. Logging is best-effort and
 * must never break the business operation that produced the entry.
 */
final class ModuleLogService
{
    public const DEFAULT_MAX_BYTES = 1048576;
    public const DEFAULT_MAX_FILES = 5;
    public const DEFAULT_RETENTION_DAYS = 30;
    public const LEVELS = ['DEBUG', 'INFO', 'WARNING', 'ERROR', 'CRITICAL'];

    private static ?self $shared = null;
    private static string $sharedKey = '';
    private int $writesSincePrune = 0;
    private bool $dirChecked = false;

    public function __construct(
        private readonly ?string $directory = null,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        private readonly int $maxFiles = self::DEFAULT_MAX_FILES,
        private readonly int $retentionDays = self::DEFAULT_RETENTION_DAYS
    ) {
    }

    public static function shared(): self
    {
        $key = (string)(getenv('CRM_ONEC_LOG_DIR') ?: '') . '|' . (string)(getenv('CRM_STORAGE_BASE') ?: '');
        if (self::$shared === null || self::$sharedKey !== $key) {
            self::$shared = new self();
            self::$sharedKey = $key;
        }
        return self::$shared;
    }

    public function debug(string $event, string $message = '', array $context = [], ?int $organizationId = null): void
    {
        $this->log('DEBUG', $event, $message, $context, $organizationId);
    }

    public function info(string $event, string $message = '', array $context = [], ?int $organizationId = null): void
    {
        $this->log('INFO', $event, $message, $context, $organizationId);
    }

    public function warning(string $event, string $message = '', array $context = [], ?int $organizationId = null): void
    {
        $this->log('WARNING', $event, $message, $context, $organizationId);
    }

    public function error(string $event, string $message = '', array $context = [], ?int $organizationId = null): void
    {
        $this->log('ERROR', $event, $message, $context, $organizationId);
    }

    public function critical(string $event, string $message = '', array $context = [], ?int $organizationId = null): void
    {
        $this->log('CRITICAL', $event, $message, $context, $organizationId);
    }

    /** @param array<string,mixed> $context */
    public function log(string $level, string $event, string $message = '', array $context = [], ?int $organizationId = null): void
    {
        try {
            $level = strtoupper(trim($level));
            if (!in_array($level, self::LEVELS, true)) {
                $level = 'INFO';
            }
            $entry = [
                'ts' => gmdate('Y-m-d H:i:s'),
                'level' => $level,
                'event' => mb_substr(trim($event), 0, 100, 'UTF-8'),
                'message' => mb_substr($this->cleanString($message), 0, 500, 'UTF-8'),
            ];
            if ($organizationId !== null && $organizationId > 0) {
                $entry['org'] = $organizationId;
            }
            if ($context !== []) {
                $safe = $this->sanitizeContext($context, 0);
                if ($safe !== []) {
                    $entry['context'] = $safe;
                }
            }
            $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($line === false) {
                return;
            }
            $line .= "\n";
            if (strlen($line) > 12000) {
                $line = json_encode([
                    'ts' => $entry['ts'],
                    'level' => $level,
                    'event' => $entry['event'],
                    'message' => mb_substr($entry['message'], 0, 200, 'UTF-8'),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            $this->writeLine((string)$line);
        } catch (\Throwable) {
            // Logging is strictly best-effort.
        }
    }

    private function writeLine(string $line): void
    {
        $dir = $this->directory();
        if ($dir === null) {
            return;
        }
        $lock = @fopen($dir . '/module.log.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            if (!@flock($lock, LOCK_EX)) {
                return;
            }
            $file = $dir . '/module.log';
            clearstatcache(true, $file);
            $size = is_file($file) ? (int)@filesize($file) : 0;
            if ($this->maxBytes > 0 && $size > 0 && ($size + strlen($line)) > $this->maxBytes) {
                $this->rotateLocked($file);
                clearstatcache(true, $file);
            }
            @file_put_contents($file, $line, FILE_APPEND);
            @chmod($file, 0640);
            $this->writesSincePrune++;
            if ($this->writesSincePrune >= 50) {
                $this->pruneLocked($dir);
                $this->writesSincePrune = 0;
            }
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function rotateLocked(string $file): void
    {
        if ($this->maxFiles <= 0) {
            @unlink($file);
            return;
        }
        for ($i = $this->maxFiles; $i >= 1; $i--) {
            $current = $file . '.' . $i;
            if (!is_file($current)) {
                continue;
            }
            if ($i >= $this->maxFiles) {
                @unlink($current);
            } else {
                @rename($current, $file . '.' . ($i + 1));
            }
        }
        @rename($file, $file . '.1');
        @touch($file);
        @chmod($file, 0640);
    }

    /** Drop archives beyond the configured count or retention window. */
    public function prune(): void
    {
        $dir = $this->directory();
        if ($dir === null) {
            return;
        }
        $lock = @fopen($dir . '/module.log.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            if (@flock($lock, LOCK_EX)) {
                $this->pruneLocked($dir);
            }
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function pruneLocked(string $dir): void
    {
        $file = $dir . '/module.log';
        $archives = glob($file . '.*') ?: [];
        $cutoff = $this->retentionDays > 0 ? time() - $this->retentionDays * 86400 : null;
        foreach ($archives as $archive) {
            if (preg_match('/^module\.log\.(\d+)$/', basename($archive), $m) !== 1) {
                continue;
            }
            $index = (int)$m[1];
            $expired = false;
            if ($this->retentionDays > 0) {
                clearstatcache(true, $archive);
                $mtime = (int)@filemtime($archive);
                $expired = $mtime > 0 && time() - $mtime > $this->retentionDays * 86400;
            }
            if ($index > $this->maxFiles || $expired) {
                @unlink($archive);
            } elseif ($cutoff !== null && @filemtime($archive) !== false && @filemtime($archive) < $cutoff) {
                @unlink($archive);
            }
        }
    }

    /** @return array{entries:array<int,array<string,mixed>>,meta:array<string,mixed>} */
    public function tail(int $limit = 200, string $level = 'all', string $search = ''): array
    {
        $limit = max(1, min(500, $limit));
        $level = strtoupper(trim($level));
        if ($level === 'ALL' || !in_array($level, self::LEVELS, true)) {
            $level = '';
        }
        $search = trim($search);
        if (mb_strlen($search, 'UTF-8') > 100) {
            $search = mb_substr($search, 0, 100, 'UTF-8');
        }
        $entries = [];
        $files = [$this->activePath()];
        for ($i = 1; $i <= max(0, $this->maxFiles); $i++) {
            $files[] = $this->activePath() . '.' . $i;
        }
        foreach ($files as $file) {
            if (count($entries) >= $limit) {
                break;
            }
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!is_array($lines)) {
                continue;
            }
            for ($i = count($lines) - 1; $i >= 0 && count($entries) < $limit; $i--) {
                $entry = $this->decodeLine((string)$lines[$i]);
                if ($entry === null) {
                    continue;
                }
                if ($level !== '' && $entry['level'] !== $level) {
                    continue;
                }
                if ($search !== '' && !$this->matches($entry, $search)) {
                    continue;
                }
                $entries[] = $entry;
            }
        }
        return ['entries' => $entries, 'meta' => $this->meta()];
    }

    /** @return array<string,mixed> */
    public function meta(): array
    {
        $file = $this->activePath();
        $size = is_file($file) ? (int)@filesize($file) : 0;
        $archives = [];
        for ($i = 1; $i <= max(0, $this->maxFiles); $i++) {
            $path = $file . '.' . $i;
            if (is_file($path)) {
                $archives[] = [
                    'name' => 'module.log.' . $i,
                    'size_bytes' => (int)@filesize($path),
                    'modified_at' => gmdate('Y-m-d H:i:s', (int)@filemtime($path)),
                ];
            }
        }
        return [
            'file' => 'module.log',
            'location' => 'logs/modules/crm.one-c-connect/module.log',
            'size_bytes' => $size,
            'max_bytes' => $this->maxBytes,
            'max_files' => $this->maxFiles,
            'retention_days' => $this->retentionDays,
            'archives' => $archives,
            'utc' => true,
        ];
    }

    public function clear(): bool
    {
        $dir = $this->directory();
        if ($dir === null) {
            return false;
        }
        $lock = @fopen($dir . '/module.log.lock', 'c');
        if ($lock === false) {
            return false;
        }
        try {
            if (!@flock($lock, LOCK_EX)) {
                return false;
            }
            @file_put_contents($this->activePath(), '');
            for ($i = 1; $i <= max(0, $this->maxFiles); $i++) {
                $path = $this->activePath() . '.' . $i;
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            return true;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function directory(): ?string
    {
        $dir = $this->resolveDirectory();
        if (!$this->dirChecked) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            if (is_dir($dir)) {
                $htaccess = $dir . '/.htaccess';
                if (!is_file($htaccess)) {
                    @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
                }
            }
            $this->dirChecked = true;
        }
        return is_dir($dir) && is_writable($dir) ? $dir : null;
    }

    private function resolveDirectory(): string
    {
        if ($this->directory !== null && trim($this->directory) !== '') {
            return rtrim($this->directory, '/');
        }
        $override = trim((string)(getenv('CRM_ONEC_LOG_DIR') ?: ''));
        if ($override !== '') {
            return rtrim($override, '/');
        }
        $base = trim((string)(getenv('CRM_STORAGE_BASE') ?: ''));
        if ($base === '') {
            $base = dirname(__DIR__, 4) . '/storage_api';
        }
        return rtrim($base, '/') . '/logs/modules/crm.one-c-connect';
    }

    private function activePath(): string
    {
        return $this->resolveDirectory() . '/module.log';
    }

    /** @return array<string,mixed>|null */
    private function decodeLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '') {
            return null;
        }
        $data = json_decode($line, true);
        if (!is_array($data)) {
            return [
                'ts' => '',
                'level' => 'INFO',
                'event' => 'log.raw',
                'message' => mb_substr($this->cleanString($line), 0, 500, 'UTF-8'),
                'context' => [],
            ];
        }
        $level = strtoupper((string)($data['level'] ?? 'INFO'));
        if (!in_array($level, self::LEVELS, true)) {
            $level = 'INFO';
        }
        return [
            'ts' => (string)($data['ts'] ?? ''),
            'level' => $level,
            'event' => (string)($data['event'] ?? ''),
            'message' => (string)($data['message'] ?? ''),
            'org' => isset($data['org']) ? (int)$data['org'] : null,
            'context' => is_array($data['context'] ?? null) ? $data['context'] : [],
        ];
    }

    /** @param array<string,mixed> $entry */
    private function matches(array $entry, string $needle): bool
    {
        $haystack = json_encode([
            $entry['event'] ?? '',
            $entry['message'] ?? '',
            $entry['context'] ?? [],
            $entry['org'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        return mb_stripos($haystack, $needle, 0, 'UTF-8') !== false;
    }

    /** @param array<mixed> $context @return array<mixed> */
    private function sanitizeContext(array $context, int $depth): array
    {
        if ($depth > 4) {
            return ['[depth_limit]'];
        }
        $out = [];
        $count = 0;
        foreach ($context as $key => $value) {
            if ($count >= 50) {
                $out['[truncated]'] = true;
                break;
            }
            $count++;
            $name = (string)$key;
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $out[$name] = '[redacted]';
                continue;
            }
            if (is_array($value)) {
                $out[$name] = $this->sanitizeContext($value, $depth + 1);
            } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $out[$name] = $value;
            } else {
                $out[$name] = $this->sanitizeString((string)$value);
            }
        }
        return $out;
    }

    private function isSensitiveKey(string $key): bool
    {
        return preg_match('/(^|_)(password|passwd|secret|token|authorization|cookie|credentials?|encrypted|raw_body|body|text|content|prompt|api_key|session)($|_)/i', $key) === 1;
    }

    private function sanitizeString(string $value): string
    {
        $value = $this->cleanString($value);
        if (preg_match('/^(Bearer|Basic)\s+/i', $value) === 1) {
            return '[redacted]';
        }
        if (mb_strlen($value, 'UTF-8') > 300) {
            return mb_substr($value, 0, 300, 'UTF-8') . '…';
        }
        return $value;
    }

    private function cleanString(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
