<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Http;

/**
 * Strict streaming downloader for the file node.
 *
 * HTTPS only, no redirects, bounded connect/total time, a hard byte cap that is
 * enforced while writing (not after), and a private temporary file created
 * outside the web root with an exclusive name. The caller validates the MIME
 * and registers the file through the core FileService.
 *
 * An interrupted transfer is resumed with a byte range. A resumed part is
 * accepted only when the server answers 206 with the exact offset already on
 * disk and the same ETag; a changed ETag, a false 206 or a mismatched
 * Content-Range fails closed instead of mixing two file versions.
 */
final class CurlFileFetcher implements FileFetcherInterface
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly string $tmpDir)
    {
    }

    public function fetch(
        string $url,
        string $authHeader,
        int $maxBytes,
        int $connectTimeoutSeconds = 3,
        int $totalTimeoutSeconds = 15
    ): array {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
            return ['ok' => false, 'error' => 'unsafe_url'];
        }
        if (!is_dir($this->tmpDir) && !@mkdir($this->tmpDir, 0700, true)) {
            return ['ok' => false, 'error' => 'tmp_unavailable'];
        }
        $path = $this->tmpDir . '/onec_' . bin2hex(random_bytes(16)) . '.part';
        $received = 0;
        $etag = '';
        $contentType = '';
        $lastStatus = 0;
        $lastError = 'transport_error';
        $expectedTotal = 0;
        $lastPartial = false;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $partPath = $path . '.' . $attempt;
            $result = $this->attempt(
                $url,
                $authHeader,
                $received,
                max(1, $maxBytes - $received),
                $connectTimeoutSeconds,
                $totalTimeoutSeconds,
                $partPath
            );
            $lastStatus = (int)$result['status'];
            $lastError = (string)$result['error'];
            if ($result['too_large']) {
                $this->cleanup([$path, $partPath]);
                return ['ok' => false, 'error' => 'file_too_large', 'http_status' => $lastStatus];
            }
            $partSize = (int)$result['received'];
            $partial = $result['error'] === 'interrupted' || $result['error'] === 'timeout';
            $lastPartial = $partial;

            if ($partial && $partSize > 0) {
                if ($lastStatus === 206) {
                    if ($received === 0 || (int)$result['range_start'] !== $received) {
                        $this->cleanup([$path, $partPath]);
                        return ['ok' => false, 'error' => 'invalid_range_response', 'http_status' => $lastStatus];
                    }
                    $partEtag = (string)$result['etag'];
                    if ($etag === '' || $partEtag === '' || str_starts_with($etag, 'W/') || str_starts_with($partEtag, 'W/')
                        || !hash_equals($etag, $partEtag)) {
                        $this->cleanup([$path, $partPath]);
                        return ['ok' => false, 'error' => 'file_changed', 'http_status' => $lastStatus];
                    }
                    $this->appendPart($path, $partPath, $received);
                    $received += $partSize;
                } else {
                    if ($received > 0) {
                        // Range was ignored: keep only the fresh prefix.
                        @rename($partPath, $path);
                        $received = $partSize;
                    } else {
                        $this->appendPart($path, $partPath, 0);
                        $received += $partSize;
                    }
                    $etag = (string)$result['etag'];
                }
                if ((int)$result['range_total'] > 0) {
                    $expectedTotal = (int)$result['range_total'];
                }
                continue;
            }

            if ($result['error'] !== '') {
                $this->cleanup([$path, $partPath]);
                return ['ok' => false, 'error' => $lastError, 'http_status' => $lastStatus];
            }

            if ($lastStatus === 206) {
                if ($received === 0) {
                    $this->cleanup([$path, $partPath]);
                    return ['ok' => false, 'error' => 'invalid_range_response', 'http_status' => $lastStatus];
                }
                if ((int)$result['range_start'] !== $received) {
                    $this->cleanup([$path, $partPath]);
                    return ['ok' => false, 'error' => 'invalid_range_response', 'http_status' => $lastStatus];
                }
                if ($etag !== '' && (string)$result['etag'] !== '' && !hash_equals($etag, (string)$result['etag'])) {
                    $this->cleanup([$path, $partPath]);
                    return ['ok' => false, 'error' => 'file_changed', 'http_status' => $lastStatus];
                }
                $this->appendPart($path, $partPath, $received);
            } elseif ($lastStatus === 200) {
                // A server that ignores Range causes a safe full restart rather
                // than appending a second copy of the beginning.
                @rename($partPath, $path);
                if (!is_file($path)) {
                    $this->cleanup([$path, $partPath]);
                    return ['ok' => false, 'error' => 'tmp_unavailable', 'http_status' => $lastStatus];
                }
                $etag = (string)$result['etag'];
                $received = 0;
            } else {
                $this->cleanup([$path, $partPath]);
                $error = $lastStatus === 429
                    ? 'rate_limited'
                    : ($lastStatus > 0 ? 'http_' . $lastStatus : 'transport_error');
                return ['ok' => false, 'error' => $error, 'http_status' => $lastStatus];
            }

            if ($lastStatus === 206) {
                $partEtag = (string)$result['etag'];
                if ($etag !== '' && ($partEtag === '' || !hash_equals($etag, $partEtag))) {
                    $this->cleanup([$path]);
                    return ['ok' => false, 'error' => 'file_changed', 'http_status' => $lastStatus];
                }
                if ($etag === '' && $partEtag !== '') {
                    $etag = $partEtag;
                }
            } elseif ($lastStatus === 200) {
                $etag = (string)$result['etag'];
            }
            $received += $partSize;
            if ((string)$result['content_type'] !== '') {
                $contentType = (string)$result['content_type'];
            }
            if ((int)$result['range_total'] > 0) {
                $expectedTotal = (int)$result['range_total'];
            }
            if ($partSize > 0) {
                $lastError = '';
                break;
            }
            $this->cleanup([$path]);
            return ['ok' => false, 'error' => 'empty_file', 'http_status' => $lastStatus];
        }

        if ($received <= 0) {
            $this->cleanup([$path]);
            return ['ok' => false, 'error' => $lastError !== '' ? $lastError : 'empty_file', 'http_status' => $lastStatus];
        }
        if (($expectedTotal > 0 && $received !== $expectedTotal) || ($lastPartial && $expectedTotal === 0)) {
            $this->cleanup([$path]);
            return ['ok' => false, 'error' => 'incomplete_transfer', 'http_status' => $lastStatus];
        }
        @chmod($path, 0600);
        return [
            'ok' => true,
            'path' => $path,
            'size' => $received,
            'sha256' => (string)hash_file('sha256', $path),
            'mime' => $contentType,
            'http_status' => $lastStatus,
        ];
    }

    /**
     * @return array{status:int,error:string,too_large:bool,received:int,etag:string,content_type:string,range_start:int,range_total:int}
     */
    private function attempt(
        string $url,
        string $authHeader,
        int $offset,
        int $maxBytes,
        int $connectTimeoutSeconds,
        int $totalTimeoutSeconds,
        string $partPath
    ): array {
        $handle = @fopen($partPath, 'xb');
        if ($handle === false) {
            return [
                'status' => 0, 'error' => 'tmp_unavailable', 'too_large' => false, 'received' => 0,
                'etag' => '', 'content_type' => '', 'range_start' => 0, 'range_total' => 0,
            ];
        }
        $received = 0;
        $tooLarge = false;
        $contentType = '';
        $etag = '';
        $rangeStart = -1;
        $rangeTotal = 0;
        $status = 0;
        $badRange = false;
        $contentEncoding = '';
        $curl = curl_init($url);
        $headers = ['Accept: application/octet-stream', 'Accept-Encoding: identity'];
        if ($offset > 0) {
            $headers[] = 'Range: bytes=' . $offset . '-';
        }
        if ($authHeader !== '') {
            $headers[] = 'Authorization: ' . $authHeader;
        }
        curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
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
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$contentType, &$contentEncoding, &$etag, &$rangeStart, &$rangeTotal, &$status, &$badRange, $offset): int {
                $trimmed = trim($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $m) === 1) {
                    $status = (int)$m[1];
                    if ($offset > 0 && !in_array($status, [200, 206], true)) {
                        $badRange = true;
                    }
                } elseif (stripos($trimmed, 'content-type:') === 0) {
                    $contentType = trim(substr($trimmed, strlen('content-type:')));
                } elseif (stripos($trimmed, 'content-encoding:') === 0) {
                    $contentEncoding = trim(substr($trimmed, strlen('content-encoding:')));
                } elseif (stripos($trimmed, 'etag:') === 0) {
                    $etag = trim(substr($trimmed, strlen('etag:')));
                } elseif (stripos($trimmed, 'content-range:') === 0) {
                    $value = trim(substr($trimmed, strlen('content-range:')));
                    if (preg_match('#^bytes\s+(\d+)-(\d+)/(\d+|\*)$#i', $value, $m) === 1) {
                        $rangeStart = (int)$m[1];
                        $rangeTotal = $m[3] === '*' ? 0 : (int)$m[3];
                    } else {
                        $badRange = true;
                    }
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($handle, &$received, &$tooLarge, &$badRange, $maxBytes): int {
                $length = strlen($chunk);
                if ($badRange) {
                    return 0;
                }
                if ($received + $length > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $written = fwrite($handle, $chunk);
                if ($written !== $length) {
                    return 0;
                }
                $received += $length;
                return $length;
            },
        ]);
        $ok = curl_exec($curl);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        if ($status === 0) {
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        }
        curl_close($curl);
        fclose($handle);

        $reason = '';
        $encoding = strtolower(trim($contentEncoding));
        if ($encoding !== '' && $encoding !== 'identity') {
            $reason = 'unsupported_encoding';
        } elseif ($badRange && !$tooLarge) {
            $reason = 'invalid_range_response';
        } elseif ($tooLarge) {
            $reason = 'file_too_large';
        } elseif ($ok === false || $errno !== 0) {
            $reason = in_array($errno, [18, 28], true) ? ($errno === 28 ? 'timeout' : 'interrupted') : 'transport_error';
        }

        return [
            'status' => $status,
            'error' => $reason,
            'too_large' => $tooLarge,
            'received' => $received,
            'etag' => $etag,
            'content_type' => $contentType,
            'range_start' => $rangeStart,
            'range_total' => $rangeTotal,
        ];
    }

    private function appendPart(string $path, string $partPath, int $offset): void
    {
        if ($offset === 0) {
            @rename($partPath, $path);
            return;
        }
        $target = @fopen($path, 'ab');
        $source = @fopen($partPath, 'rb');
        if ($target !== false && $source !== false) {
            stream_copy_to_stream($source, $target);
        }
        if ($source !== false) {
            fclose($source);
        }
        if ($target !== false) {
            fclose($target);
        }
        @unlink($partPath);
    }

    /** @param array<int,string> $paths */
    private function cleanup(array $paths): void
    {
        foreach ($paths as $candidate) {
            @unlink($candidate);
        }
    }
}
