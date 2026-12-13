<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Http;

interface TransportInterface
{
    /**
     * Perform one HTTPS request. Implementations must never follow redirects.
     *
     * @param array<string,string> $headers
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body = null,
        int $connectTimeoutSeconds = 2,
        int $totalTimeoutSeconds = 5,
        int $maxResponseBytes = 1048576
    ): HttpResponse;
}
