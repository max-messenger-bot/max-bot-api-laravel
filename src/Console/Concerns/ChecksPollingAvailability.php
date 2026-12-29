<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Concerns;

use MaxMessenger\Bot\MaxApiClient;
use Symfony\Component\Console\Exception\RuntimeException;

use function sprintf;

trait ChecksPollingAvailability
{
    /**
     * Прерывает запуск Long Polling при активной подписке Webhook и подсказывает, как её удалить.
     */
    private function assertPollingAvailable(MaxApiClient $api, int $botId): void
    {
        if ($api->getSubscriptions()->getSubscriptions() !== []) {
            throw new RuntimeException(sprintf(
                'У бота "%s" есть подписка на Webhook, Long Polling не работает. '
                . 'Удалите её: php artisan max:webhook:delete %s',
                $botId,
                $botId,
            ));
        }
    }
}
