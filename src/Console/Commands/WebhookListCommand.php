<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Services\BotManagerService;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

use function implode;

/**
 * Показывает подписки ботов на Webhook.
 */
final class WebhookListCommand extends Command
{
    use ResolvesBots;

    protected $description = 'Показать подписки бота МАКС на Webhook';
    protected $signature = 'max:webhook:list
        {bot? : ID бота в МАКС}
        {--all : Для всех ботов}';

    public function handle(BotManagerService $manager): int
    {
        $definitions = $this->selectBots($manager, true);

        $this->output->title('Подписки ботов МАКС на Webhook');

        $failed = false;
        foreach ($definitions as $definition) {
            $this->output->section(self::botTitle($definition));

            try {
                $subscriptions = $manager->api($definition->id)->getSubscriptions()->getSubscriptions();
            } catch (Throwable $exception) {
                $this->components->error($exception->getMessage());
                $failed = true;

                continue;
            }

            if ($subscriptions === []) {
                $this->line('<fg=bright-yellow>Подписок нет.</>');

                continue;
            }

            $rows = [];
            $botUrl = $manager->webhookUrl($definition->id);
            foreach ($subscriptions as $subscription) {
                $url = OutputFormatter::escape($subscription->getUrl());
                $updateTypes = $subscription->getUpdateTypesRaw();
                $rows[] = [
                    (string) $definition->id,
                    $definition->name ?? '',
                    $subscription->getUrl() === $botUrl ? '<fg=bright-yellow>' . $url . '</>' : $url,
                    match ($updateTypes) {
                        null => 'все',
                        [] => 'пусто',
                        default => implode(', ', $updateTypes),
                    },
                    $subscription->getTime()->format('Y-m-d H:i:s'),
                ];
            }
            $this->table(['ID бота', 'Имя бота', 'Адрес', 'Типы событий', 'Создана'], $rows, tableStyle: 'box');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
