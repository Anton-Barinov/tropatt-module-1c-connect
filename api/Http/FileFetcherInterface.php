<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Http;

interface FileFetcherInterface
{
    /**
     * Stream one file to a private temporary path.
     *
     * @return array{ok:bool,path?:string,size?:int,sha256?:string,mime?:string,error?:string,http_status?:int}
     */
    public function fetch(
        string $url,
        string $authHeader,
        int $maxBytes,
        int $connectTimeoutSeconds = 3,
        int $totalTimeoutSeconds = 15
    ): array;
}
