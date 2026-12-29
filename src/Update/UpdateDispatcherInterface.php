<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Update;

use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Exceptions\TemporaryFailureExceptionInterface;

/**
 * Принимает события Webhook и Long Polling и передаёт их на обработку.
 */
interface UpdateDispatcherInterface
{
    /**
     * Принимает событие к обработке.
     *
     * @throws TemporaryFailureExceptionInterface При временном сбое, допускающем повторную доставку.
     */
    public function dispatch(int $botId, Update $update): void;
}
