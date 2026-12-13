<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Http;

/** Immutable transport response. Bodies are bounded before this object exists. */
final class HttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly string $error = '',
        public readonly bool $timedOut = false,
        public readonly int $elapsedMs = 0,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->error === '' && $this->status >= 200 && $this->status < 300;
    }

    /** @return array<string,mixed>|null */
    public function json(): ?array
    {
        if ($this->body === '') {
            return null;
        }
        $decoded = json_decode($this->body, true, 32);
        return is_array($decoded) ? $decoded : null;
    }

    public function retryAfter(): ?int
    {
        foreach ($this->headers as $name => $value) {
            if (strtolower((string)$name) === 'retry-after') {
                $raw = trim((string)(is_array($value) ? ($value[0] ?? '') : $value));
                if (preg_match('/^\d{1,5}$/', $raw) === 1) {
                    return min(3600, (int)$raw);
                }
            }
        }
        return null;
    }
}
