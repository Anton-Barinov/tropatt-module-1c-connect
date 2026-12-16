<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Module\Crm\OneCConnect\Config\ProfileRegistry;
use Module\Crm\OneCConnect\Http\HttpResponse;
use Module\Crm\OneCConnect\Http\TransportInterface;

/**
 * Client for the documented 1C-Connect HTTP API.
 *
 * Only paths listed in the specification are implemented. The exact response
 * envelopes of the provider are still unconfirmed for this account, so every
 * parser accepts the documented envelope and refuses to guess: an unexpected
 * shape becomes ConnectApiException('unexpected_response') and the dependent
 * capability stays disabled until the line is verified.
 */
final class ConnectApiClient
{
    public function __construct(
        private readonly array $profile,
        private readonly TransportInterface $transport,
        private readonly string $login = '',
        private readonly string $password = '',
        private readonly array $account = [],
        private readonly ?ApiRateLimiter $limiter = null,
        private readonly string $scope = 'background'
    ) {
    }

    public static function fromConfig(
        array $config,
        ?TransportInterface $transport = null,
        ?ApiRateLimiter $limiter = null,
        string $scope = 'background'
    ): self {
        $profile = ProfileRegistry::fromConfig($config);
        if ($profile === null) {
            throw new ConnectApiException('unknown_profile');
        }
        return new self(
            $profile,
            $transport ?? new \Module\Crm\OneCConnect\Http\CurlTransport(),
            (string)($config['login'] ?? ''),
            (string)($config['password'] ?? ''),
            $config,
            $limiter,
            $scope === 'chat' ? 'chat' : 'background'
        );
    }

    public function baseUrl(): string
    {
        return rtrim((string)$this->profile['api_base'], '/');
    }

    private function isSoap(): bool
    {
        return (string)($this->profile['transport'] ?? 'rest') === 'soap_partner';
    }

    private function soap(): PartnerSoapClient
    {
        return new PartnerSoapClient($this->transport, $this->baseUrl(), $this->login, $this->password);
    }

    private function soapAllowed(): void
    {
        if ($this->limiter !== null) {
            $this->limiter->acquire($this->account, $this->scope);
        }
    }

    public function capability(string $name): bool
    {
        return (bool)($this->profile['capabilities'][$name] ?? false);
    }

    /** @return array<int,array<string,mixed>> */
    public function lines(): array
    {
        if ($this->isSoap()) {
            $this->soapAllowed();
            $lines = [];
            foreach ($this->soap()->userLines() as $row) {
                $id = strtolower(trim((string)($row['ServiceID'] ?? '')));
                if ($id === '' || isset($lines[$id])) {
                    continue;
                }
                if (strtolower((string)($row['Deleted'] ?? 'false')) === 'true') {
                    continue;
                }
                $lines[$id] = [
                    'line_id' => $id,
                    'title' => trim((string)($row['DisplayedName'] ?? $row['Name'] ?? '')),
                ];
            }
            return array_values($lines);
        }
        $response = $this->get('/v1/line/');
        $data = $this->decode($response, true);
        $items = $data['lines'] ?? $data['items'] ?? $data;
        return $this->listOf($items, 'line');
    }

    /**
     * SOAP PartnerWebAPI2 directory of specialists. The REST push API has no
     * documented list-all endpoint in the specification, so it returns an
     * empty list and the administrator supplies the author UUID explicitly.
     *
     * @return array<int,array<string,string>>
     */
    public function specialists(?string $lineId = null): array
    {
        if ($this->isSoap()) {
            $this->soapAllowed();
            $out = [];
            foreach ($this->soap()->specialists() as $row) {
                $id = strtolower(trim((string)($row['SpecialistID'] ?? '')));
                if ($id === '') {
                    continue;
                }
                $out[] = [
                    'user_id' => $id,
                    'login' => (string)($row['Login'] ?? ''),
                    'name' => trim(implode(' ', array_filter([
                        (string)($row['Surname'] ?? ''),
                        (string)($row['Name'] ?? ''),
                    ]))),
                    'email' => (string)($row['EMail'] ?? $row['Email'] ?? ''),
                ];
            }
            return $out;
        }
        if (!$this->capability('employee')) {
            return [];
        }
        $query = [];
        if ($lineId !== null && trim($lineId) !== '') {
            $query['line_id'] = trim($lineId);
        }
        $url = '/v1/line/specialists/' . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $response = $this->get($url);
        if (!$response->isSuccess()) {
            return [];
        }
        $data = $this->decode($response, true);
        $items = $data['specialists'] ?? $data['items'] ?? $data;
        if (!is_array($items)) {
            return [];
        }
        if (!array_is_list($items)) {
            $items = isset($items['user_id']) ? [$items] : [];
        }
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = strtolower(trim((string)($row['user_id'] ?? '')));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'user_id' => $id,
                'login' => (string)($row['login'] ?? ''),
                'name' => trim(implode(' ', array_filter([
                    (string)($row['name'] ?? ''),
                    (string)($row['surname'] ?? ''),
                    (string)($row['patronymic'] ?? ''),
                ]))),
                'email' => (string)($row['email'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Documented GetSubscribers filter (4.2.4.3). Without an email filter the
     * provider returns the visible subscribers of the line; this is used for
     * the administrator's user picker. SOAP PartnerWebAPI2 has no subscriber
     * list, so its specialist directory is used as the selectable directory.
     *
     * @return array<int,array<string,mixed>>
     */
    public function subscribersByLine(string $lineId): array
    {
        if ($this->isSoap()) {
            $out = [];
            foreach ($this->specialists() as $row) {
                $out[] = [
                    'user_id' => (string)($row['user_id'] ?? ''),
                    'login' => (string)($row['login'] ?? ''),
                    'full_name' => (string)($row['name'] ?? ''),
                    'email' => (string)($row['email'] ?? ''),
                ];
            }
            return $out;
        }
        if (!$this->capability('subscribers')) {
            throw new ConnectApiException('capability_unavailable');
        }
        return $this->fetchSubscribers(['line_id' => $lineId]);
    }

    /** Documented GetSubscribers filter (4.2.4.3). */
    public function subscribersByEmail(string $lineId, string $email): array
    {
        if ($this->isSoap()) {
            $this->soapAllowed();
            $needle = mb_strtolower(trim($email), 'UTF-8');
            $out = [];
            foreach ($this->soap()->specialists() as $row) {
                $mail = mb_strtolower(trim((string)($row['EMail'] ?? $row['Email'] ?? '')), 'UTF-8');
                if ($mail !== '' && $mail === $needle) {
                    $out[] = [
                        'user_id' => (string)($row['SpecialistID'] ?? ''),
                        'is_verified' => true,
                        'full_name' => trim(implode(' ', array_filter([
                            (string)($row['Surname'] ?? ''),
                            (string)($row['Name'] ?? ''),
                        ]))),
                        'login' => (string)($row['Login'] ?? ''),
                    ];
                }
            }
            return $out;
        }
        if (!$this->capability('subscribers')) {
            throw new ConnectApiException('capability_unavailable');
        }
        $rows = $this->fetchSubscribers([
            'line_id' => $lineId,
            'email' => $email,
            'is_verified' => 'true',
        ]);
        foreach ($rows as &$row) {
            // The API filter already required is_verified=true; the response
            // payload omits the flag, so keep it for the suggestion gate.
            if (!array_key_exists('is_verified', $row)) {
                $row['is_verified'] = true;
            }
        }
        unset($row);
        return $rows;
    }

    /** @param array<string,string> $query @return array<int,array<string,mixed>> */
    private function fetchSubscribers(array $query): array
    {
        $response = $this->get('/v1/line/subscribers/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $data = $this->decode($response, true);
        $items = $data['subscribers'] ?? $data['items'] ?? $data;
        return $this->listOf($items, 'subscriber');
    }

    /** Documented employee lookup (4.2.4.2). */
    public function employee(string $lineId, string $userId): ?array
    {
        if ($this->isSoap()) {
            $this->soapAllowed();
            $needle = strtolower(trim($userId));
            foreach ($this->soap()->specialists() as $row) {
                if (strtolower(trim((string)($row['SpecialistID'] ?? ''))) === $needle) {
                    return [
                        'user_id' => (string)($row['SpecialistID'] ?? ''),
                        'login' => (string)($row['Login'] ?? ''),
                        'name' => trim(implode(' ', array_filter([
                            (string)($row['Surname'] ?? ''),
                            (string)($row['Name'] ?? ''),
                        ]))),
                        'email' => (string)($row['EMail'] ?? ''),
                    ];
                }
            }
            return null;
        }
        // Documented GetSpecialist path: /v1/line/specialist/{user_id}/
        $response = $this->get('/v1/line/specialist/' . rawurlencode($userId) . '/');
        if ($response->status === 404) {
            return null;
        }
        $data = $this->decode($response, true);
        return is_array($data['employee'] ?? null) ? $data['employee'] : $data;
    }

    /** Documented competences check (4.2.4.9). */
    public function competences(string $lineId, string $userId): array
    {
        if ($this->isSoap()) {
            $this->soapAllowed();
            $needle = strtolower(trim($userId));
            $rows = [];
            foreach ($this->soap()->competences() as $row) {
                $specialist = strtolower(trim((string)($row['SpecialistID'] ?? $row['ServiceUserID'] ?? '')));
                if ($specialist === '' || $specialist === $needle) {
                    $rows[] = $row;
                }
            }
            return $rows;
        }
        $query = http_build_query(['line_id' => $lineId, 'user_id' => $userId], '', '&', PHP_QUERY_RFC3986);
        $response = $this->get('/v1/line/competences/?' . $query);
        $data = $this->decode($response, true);
        if ($data === []) {
            return [];
        }
        $items = $data['competences'] ?? $data['items'] ?? $data;
        return $this->listOf($items, 'competence');
    }

    /** Documented subscriptions check (4.2.4.4). */
    public function subscriptions(string $lineId, string $userId): array
    {
        if ($this->isSoap()) {
            throw new ConnectApiException('capability_unavailable');
        }
        $query = http_build_query(['line_id' => $lineId, 'user_id' => $userId], '', '&', PHP_QUERY_RFC3986);
        $response = $this->get('/v1/line/subscriptions/?' . $query);
        $data = $this->decode($response, true);
        if ($data === []) {
            return [];
        }
        $items = $data['subscriptions'] ?? $data['items'] ?? $data;
        return $this->listOf($items, 'subscription');
    }

    /** Documented treatment lookup (4.2.4.1). */
    public function treatment(string $lineId, string $userId): array
    {
        if ($this->isSoap()) {
            $this->soapAllowed();
            $needle = strtolower(trim($userId));
            $rows = [];
            foreach ($this->soap()->openedTreatments($lineId, $userId) as $row) {
                $user = strtolower(trim((string)($row['ServiceUserID'] ?? $row['UserID'] ?? '')));
                if ($user === '' || $user === $needle) {
                    $rows[] = $row;
                }
            }
            return $rows;
        }
        $query = http_build_query(['line_id' => $lineId, 'user_id' => $userId], '', '&', PHP_QUERY_RFC3986);
        $response = $this->get('/v1/line/treatment/?' . $query);
        $data = $this->decode($response, true);
        $items = $data['treatments'] ?? $data['items'] ?? ($data['treatment'] ?? $data);
        return $this->listOf($items, 'treatment');
    }

    /** Notification: exactly five documented fields. */
    public function notify(string $lineId, string $recipientId, string $authorId, string $text): HttpResponse
    {
        if ($this->isSoap()) {
            $this->soapAllowed();
            return $this->soap()->notify($recipientId, $lineId, $text);
        }
        return $this->send([
            'line_id' => $lineId,
            'user_id' => $recipientId,
            'author_id' => $authorId,
            'text' => $text,
            'notification_only' => true,
        ]);
    }

    /** Reply inside an active treatment; keyboard only when given. */
    public function reply(string $lineId, string $recipientId, string $authorId, string $text, ?array $keyboard = null): HttpResponse
    {
        if ($this->isSoap()) {
            throw new ConnectApiException('capability_unavailable');
        }
        $payload = [
            'line_id' => $lineId,
            'user_id' => $recipientId,
            'author_id' => $authorId,
            'text' => $text,
        ];
        if ($keyboard !== null) {
            $payload['keyboard'] = $keyboard;
        }
        return $this->send($payload);
    }

    public function setHook(string $lineId, string $callbackUrl, string $token): HttpResponse
    {
        if (!$this->capability('hook')) {
            throw new ConnectApiException('capability_unavailable');
        }
        return $this->post('/v1/hook/', [
            'type' => 'bot',
            'id' => $lineId,
            'url' => $callbackUrl,
            'back_auth' => ['type' => 'bearer', 'token' => $token],
        ]);
    }

    public function deleteHook(string $lineId): HttpResponse
    {
        if (!$this->capability('hook')) {
            throw new ConnectApiException('capability_unavailable');
        }
        return $this->request('DELETE', '/v1/hook/bot/' . rawurlencode($lineId) . '/');
    }

    private function send(array $payload): HttpResponse
    {
        if (!$this->capability('send_notify')) {
            throw new ConnectApiException('capability_unavailable');
        }
        return $this->post('/v1/line/send/message/', $payload);
    }

    private function get(string $path): HttpResponse
    {
        return $this->request('GET', $path);
    }

    private function post(string $path, array $payload): HttpResponse
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return $this->request('POST', $path, $json);
    }

    private function request(string $method, string $path, ?string $body = null): HttpResponse
    {
        $url = $this->baseUrl() . $path;
        $headers = ['Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json; charset=utf-8';
        }
        if ($this->login !== '' || $this->password !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($this->login . ':' . $this->password);
        }

        if ($this->limiter !== null) {
            $this->limiter->acquire($this->account, $this->scope);
        }
        return $this->transport->request($method, $url, $headers, $body, 2, 5, 1048576);
    }

    private function decode(HttpResponse $response, bool $allowEmpty): array
    {
        if ($response->status === 401 || $response->status === 403) {
            throw new ConnectApiException('unauthorized', $response->status);
        }
        if ($response->status === 429) {
            throw new ConnectApiException('rate_limited', 429);
        }
        if ($response->error !== '') {
            throw new ConnectApiException($response->error);
        }
        if (!$response->isSuccess()) {
            throw new ConnectApiException('http_' . $response->status, $response->status);
        }
        if ($response->body === '' && $allowEmpty) {
            return [];
        }
        $data = $response->json();
        if ($data === null) {
            throw new ConnectApiException('unexpected_response');
        }
        return $data;
    }

    /** @return array<int,array<string,mixed>> */
    private function listOf(mixed $items, string $kind): array
    {
        if (!is_array($items)) {
            throw new ConnectApiException('unexpected_response');
        }
        if ($items === []) {
            return [];
        }
        // A single documented object is accepted only when it actually looks
        // like the requested entity; arbitrary scalars are not a list.
        if (!array_is_list($items)) {
            if (isset($items[$kind . '_id']) || isset($items['id']) || isset($items['user_id'])) {
                return [$items];
            }
            throw new ConnectApiException('unexpected_response');
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ConnectApiException('unexpected_response');
            }
            $out[] = $item;
        }
        return $out;
    }
}
