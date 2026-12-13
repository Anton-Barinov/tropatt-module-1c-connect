<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Contract;

/**
 * Internal extension point for free-form text received in the idle dialog
 * state. The handler may only return a short hint text (delivered through the
 * normal reply path with the current menu keyboard) or null to refuse
 * handling. It must not perform external calls, tool execution or AI requests.
 */
interface IncomingMessageHandlerInterface
{
    /** Container key a future handler (e.g. a connected CRM AI) may bind. */
    public const CONTAINER_KEY = 'onec_connect.incoming_message_handler';

    public function handle(IncomingMessage $message): ?string;
}
