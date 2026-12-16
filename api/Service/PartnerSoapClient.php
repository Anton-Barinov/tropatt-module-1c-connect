<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Module\Crm\OneCConnect\Http\HttpResponse;
use Module\Crm\OneCConnect\Http\TransportInterface;

/**
 * Minimal client for the documented SOAP PartnerWebAPI2 surface.
 *
 * It is used only for profiles whose transport is "soap_partner": connection
 * checks and outbound notifications. There is no webhook, menu or reply in
 * this transport; those capabilities stay disabled in the profile.
 */
final class PartnerSoapClient
{
    private const NS_SOAP = 'http://www.w3.org/2003/05/soap-envelope';
    private const NS_PARTNER = 'http://buhphone.com/PartnerWebAPI2';
    private const NS_CORE = 'http://v8.1c.ru/8.1/data/core';

    public function __construct(
        private readonly TransportInterface $transport,
        private readonly string $endpoint,
        private readonly string $login,
        private readonly string $password
    ) {
    }

    /** @return array<int,array<string,string>> */
    public function specialists(): array
    {
        return $this->table('SpecialistRead');
    }

    /** @return array<int,array<string,string>> */
    public function userLines(): array
    {
        // ServiceLineKindRead is the documented list of support lines available
        // to the organization (ServiceID + Name/DisplayedName).
        return $this->table('ServiceLineKindRead');
    }

    /** @return array<int,array<string,string>> */
    public function competences(): array
    {
        return $this->table('CompetenceRead');
    }

    /** @return array<int,array<string,string>> */
    public function openedTreatments(string $lineId, string $userId): array
    {
        $from = gmdate('Y-m-d\TH:i:s', time() - 7 * 86400);
        $to = gmdate('Y-m-d\TH:i:s');
        return $this->table('GetOpenedServiceTreatments', [
            'OpenedFrom' => ['type' => 'datetime', 'value' => $from],
            'OpenedTo' => ['type' => 'datetime', 'value' => $to],
            'ServiceID' => ['type' => 'string', 'value' => $lineId],
            'ServiceUserID' => ['type' => 'string', 'value' => $userId],
        ]);
    }

    /** @param array<int,array{0:string,1:string}> $recipients [ServiceUserID, ServiceID] */
    public function notify(string $recipientUserId, string $lineId, string $text): HttpResponse
    {
        if ($recipientUserId === '' || $lineId === '') {
            throw new ConnectApiException('invalid_recipient');
        }
        $lines = preg_split('/\R/u', trim($text)) ?: [];
        $subject = trim((string)($lines[0] ?? ''));
        $body = trim(implode("\n", array_slice($lines, 1)));
        if ($body === '') {
            $body = trim($text);
        }
        if ($subject === '') {
            $subject = 'TropaTT';
        }
        if (mb_strlen($subject, 'UTF-8') > 150 || mb_strlen($body, 'UTF-8') > 500) {
            throw new ConnectApiException('message_too_long');
        }
        $recipients = [[$recipientUserId, $lineId]];
        $properties = [
            'Name' => ['type' => 'string', 'value' => 'TropaTT'],
            'Subject' => ['type' => 'string', 'value' => $subject],
            'Text' => ['type' => 'string', 'value' => $body],
            'Recipients' => [
                'type' => 'table',
                'columns' => ['ServiceUserID', 'ServiceID'],
                'rows' => $recipients,
            ],
        ];
        $result = $this->call('PartnerNotificationAdd', $properties);
        return new HttpResponse(200, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    /** @param array<string,mixed> $properties */
    private function call(string $operation, array $properties = []): array
    {
        $xml = $this->envelope($operation, $properties);
        $response = $this->transport->request(
            'POST',
            $this->endpoint,
            [
                'Content-Type' => 'application/soap+xml; charset=utf-8; action="' . self::NS_PARTNER . '#' . $operation . '"',
                'Authorization' => 'Basic ' . base64_encode($this->login . ':' . $this->password),
                'Accept' => 'application/soap+xml',
            ],
            $xml,
            3,
            15,
            1048576
        );
        if ($response->timedOut) {
            throw new ConnectApiException('timeout');
        }
        if ($response->status === 401 || $response->status === 403) {
            throw new ConnectApiException('unauthorized', $response->status);
        }
        if ($response->status === 429) {
            throw new ConnectApiException('rate_limited', 429);
        }
        if (!$response->isSuccess()) {
            if (str_contains($response->body, 'Fault')) {
                // A SOAP Fault carries the provider reason even with HTTP 500.
                try {
                    return $this->parse($response->body);
                } catch (ConnectApiException $fault) {
                    throw new ConnectApiException($fault->reasonCode, $response->status);
                }
            }
            throw new ConnectApiException('soap_http_' . $response->status, $response->status);
        }
        return $this->parse($response->body);
    }

    private function envelope(string $operation, array $properties): string
    {
        $body = '';
        foreach ($properties as $name => $property) {
            $body .= $this->propertyXml((string)$name, $property);
        }
        $params = $body === ''
            ? '<par:Params xsi:type="d4p1:Structure"/>'
            : '<par:Params xsi:type="d4p1:Structure">' . $body . '</par:Params>';
        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="' . self::NS_SOAP . '" xmlns:par="' . self::NS_PARTNER . '"'
            . ' xmlns:d4p1="' . self::NS_CORE . '" xmlns:xs="http://www.w3.org/2001/XMLSchema"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<soap:Body><par:' . $operation . '>' . $params . '</par:' . $operation . '></soap:Body>'
            . '</soap:Envelope>';
    }

    private function propertyXml(string $name, array $property): string
    {
        $type = (string)($property['type'] ?? 'string');
        if ($type === 'table') {
            $columns = (array)($property['columns'] ?? []);
            $rows = (array)($property['rows'] ?? []);
            $xml = '<d4p1:Value xsi:type="d4p1:ValueTable">';
            foreach ($columns as $column) {
                $xml .= '<d4p1:column><d4p1:Name>' . $this->esc((string)$column) . '</d4p1:Name>'
                    . '<d4p1:ValueType><d4p1:Type>xs:string</d4p1:Type></d4p1:ValueType></d4p1:column>';
            }
            foreach ($rows as $row) {
                $xml .= '<d4p1:row>';
                foreach ((array)$row as $value) {
                    $xml .= '<d4p1:Value xsi:type="xs:string">' . $this->esc((string)$value) . '</d4p1:Value>';
                }
                $xml .= '</d4p1:row>';
            }
            $xml .= '</d4p1:Value>';
        } else {
            $valueType = $type === 'datetime' ? 'xs:dateTime' : 'xs:string';
            $xml = '<d4p1:Value xsi:type="' . $valueType . '">' . $this->esc((string)($property['value'] ?? '')) . '</d4p1:Value>';
        }
        return '<d4p1:Property name="' . $this->esc($name) . '">' . $xml . '</d4p1:Property>';
    }

    /** @return array<int,array<string,string>> */
    private function table(string $operation, array $properties = []): array
    {
        $result = $this->call($operation, $properties);
        $data = $result['ResultData'] ?? [];
        return is_array($data) && array_is_list($data) ? $data : [];
    }

    /** @return array<string,mixed> */
    private function parse(string $body): array
    {
        if (trim($body) === '') {
            throw new ConnectApiException('empty_response');
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($body, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok) {
            throw new ConnectApiException('unexpected_response');
        }
        $xpath = new \DOMXPath($dom);
        $fault = $xpath->query('//*[local-name()="Fault"]')->item(0);
        if ($fault !== null) {
            $reason = $xpath->query('.//*[local-name()="Text"]', $fault)->item(0);
            $message = $reason instanceof \DOMNode ? trim((string)$reason->textContent) : 'soap_fault';
            throw new ConnectApiException(mb_substr($message, 0, 120, 'UTF-8'));
        }
        $return = $xpath->query('//*[local-name()="return"]')->item(0);
        if (!$return instanceof \DOMElement) {
            throw new ConnectApiException('unexpected_response');
        }
        $out = [];
        foreach ($xpath->query('./*[local-name()="Property"]', $return) as $property) {
            if (!$property instanceof \DOMElement) {
                continue;
            }
            $name = $property->getAttribute('name');
            $value = $xpath->query('./*[local-name()="Value"]', $property)->item(0);
            if (!$value instanceof \DOMElement) {
                $out[$name] = null;
                continue;
            }
            $out[$name] = $this->value($value, $xpath);
        }
        $code = strtoupper((string)($out['ResultCode'] ?? ''));
        if ($code !== '' && $code !== 'SUCCESS') {
            $message = is_string($out['ResultMessage'] ?? null) ? $out['ResultMessage'] : strtolower($code);
            throw new ConnectApiException(mb_substr($message, 0, 120, 'UTF-8'));
        }
        return $out;
    }

    private function value(\DOMElement $value, \DOMXPath $xpath): mixed
    {
        if ($xpath->query('./*[local-name()="column"]', $value)->length > 0) {
            $columns = [];
            foreach ($xpath->query('./*[local-name()="column"]', $value) as $column) {
                $name = $xpath->query('./*[local-name()="Name"]', $column)->item(0);
                $columns[] = $name instanceof \DOMNode ? trim((string)$name->textContent) : '';
            }
            $rows = [];
            foreach ($xpath->query('./*[local-name()="row"]', $value) as $row) {
                $item = [];
                $index = 0;
                foreach ($xpath->query('./*[local-name()="Value"]', $row) as $cell) {
                    $key = $columns[$index] ?? (string)$index;
                    $item[$key] = trim((string)$cell->textContent);
                    $index++;
                }
                $rows[] = $item;
            }
            return $rows;
        }
        return trim((string)$value->textContent);
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
