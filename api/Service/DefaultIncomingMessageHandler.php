<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Service;

use Module\Crm\OneCConnect\Contract\IncomingMessage;
use Module\Crm\OneCConnect\Contract\IncomingMessageHandlerInterface;

/** The only handler shipped with 1.0.0: it shows the bot menu. */
final class DefaultIncomingMessageHandler implements IncomingMessageHandlerInterface
{
    public function handle(IncomingMessage $message): ?string
    {
        return 'Что хотите записать? Выберите пункт или отправьте 1 — Задача, 2 — Работа.';
    }
}
