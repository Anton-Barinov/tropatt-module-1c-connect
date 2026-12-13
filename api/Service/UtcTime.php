<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

/** Parses the module's UTC DATETIME strings independently of the host timezone. */
final class UtcTime
{
    public static function ts(?string $value): ?int
    {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
