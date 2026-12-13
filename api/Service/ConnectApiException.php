<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use RuntimeException;

final class ConnectApiException extends RuntimeException
{
    public function __construct(public readonly string $reasonCode, int $httpStatus = 0)
    {
        parent::__construct($reasonCode, $httpStatus);
    }
}
