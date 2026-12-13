<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Contract;

/**
 * Immutable payload for an extension that handles free-form idle text.
 * Commands, files and pending text/step inputs are resolved before this
 * contract is called and never reach an extension handler.
 */
final class IncomingMessage
{
    /**
     * @param array{id?:int,public_id?:string,login?:string,full_name?:string,organization_id?:int} $actor
     */
    public function __construct(
        public readonly int $organizationId,
        public readonly array $actor,
        public readonly string $locale,
        public readonly string $correlationId,
        public readonly string $text,
        public readonly float $remainingSeconds
    ) {
    }
}
