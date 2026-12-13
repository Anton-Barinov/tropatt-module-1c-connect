<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Http;

/**
 * cURL transport with a strict, documented envelope:
 *  - HTTPS only, TLS peer and host verification on;
 *  - redirects disabled (a provider redirect never carries the Basic header);
 *  - connect timeout 2 s, whole request bounded by the caller;
 *  - response body read with a hard byte limit so a misbehaving server cannot
 *    exhaust the shared-hosting process memory.
 */
final class CurlTransport implements TransportInterface
{
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body = null,
        int $connectTimeoutSeconds = 2,
        int $totalTimeoutSeconds = 5,
        int $maxResponseBytes = 1048576
    ): HttpResponse {
        if (strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? '')) !== 'https') {
            return new HttpResponse(0, '', [], 'insecure_scheme');
        }
        if (!function_exists('curl_init')) {
            return new HttpResponse(0, '', [], 'curl_unavailable');
        }

        $started = microtime(true);
        $handle = curl_init($url);
        $received = 0;
        $tooLarge = false;
        $buffer = '';
        $responseHeaders = [];

        $lines = [];
        foreach ($headers as $name => $value) {
            $name = trim((string)$name);
            $value = trim((string)$value);
            if ($name === '' || preg_match('/^[A-Za-z0-9\-]+$/', $name) !== 1) {
                continue;
            }
            if (preg_match('/[\r\n]/', $value) === 1) {
                continue;
            }
            $lines[] = $name . ': ' . $value;
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => max(1, min(10, $connectTimeoutSeconds)),
            CURLOPT_TIMEOUT => max(1, min(30, $totalTimeoutSeconds)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_ENCODING => 'identity',
            CURLOPT_HTTP_CONTENT_DECODING => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $headerLine) use (&$responseHeaders): int {
                $length = strlen($headerLine);
                $trimmed = trim($headerLine);
                if ($trimmed !== '' && str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer, &$received, &$tooLarge, $maxResponseBytes): int {
                $received += strlen($chunk);
                if ($received > $maxResponseBytes) {
                    $tooLarge = true;
                    return 0; // abort the transfer
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $ok = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $elapsed = (int)round((microtime(true) - $started) * 1000);
        curl_close($handle);

        if ($tooLarge) {
            return new HttpResponse($status, '', $responseHeaders, 'response_too_large', false, $elapsed);
        }
        if ($ok === false || $errno !== 0) {
            $timedOut = $errno === 28;
            return new HttpResponse($status, '', $responseHeaders, $timedOut ? 'timeout' : 'transport_error', $timedOut, $elapsed);
        }

        return new HttpResponse($status, $buffer, $responseHeaders, '', false, $elapsed);
    }
}
