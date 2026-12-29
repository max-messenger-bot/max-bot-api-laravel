<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Console\Concerns\ResolvesUpdateTypes;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

use function array_column;
use function sort;

/**
 * Проверяет наличие ожидаемых подписок на Webhook и показывает лишние.
 */
final class WebhookCheckCommand extends Command
{
    use ResolvesBots;
    use ResolvesUpdateTypes;

    protected $description = 'Проверить наличие ожидаемых подписок на Webhook и показать лишние';
    protected $signature = 'max:webhook:check
        {bot? : ID бота в МАКС}
        {--all : Для всех ботов}';

    public function handle(BotManagerService $manager, PackageConfig $config): int
    {
        $this->output->warning('Команда не проверяет корректность секретного слова Webhook.');

        $definitions = $this->selectBots($manager, true);
        $webhookEnabled = $config->boolean('webhook.enabled') ?? false;

        $this->output->title('Некорректные подписки ботов МАКС на Webhook');

        $failed = false;
        foreach ($definitions as $definition) {
            $subscriptionExpected = $webhookEnabled && $definition->hasSecret();
            try {
                $types = $subscriptionExpected ? $this->resolveUpdateTypes($definition, $config) : null;
                $expectedTypes = $types !== null ? array_column($types, 'value') : [];
                sort($expectedTypes);

                $subscriptions = $manager->api($definition->id)->getSubscriptions()->getSubscriptions();
                $botUrl = $manager->webhookUrl($definition->id);
            } catch (Throwable $exception) {
                $this->output->section(self::botTitle($definition));
                $this->components->error($exception->getMessage());
                $failed = true;

                continue;
            }

            $rows = [];
            $subscriptionFound = false;
            $typesMismatch = false;
            foreach ($subscriptions as $subscription) {
                if ($subscriptionExpected && $subscription->getUrl() === $botUrl) {
                    $subscriptionFound = true;
                    $actualTypes = $subscription->getUpdateTypesRaw() ?? [];
                    sort($actualTypes);
                    if ($actualTypes === $expectedTypes) {
                        continue;
                    }

                    $typesMismatch = true;
                }

                $rows[] = [
                    (string) $definition->id,
                    $definition->name ?? '',
                    OutputFormatter::escape($subscription->getUrl()),
                    $subscription->getTime()->format('Y-m-d H:i:s'),
                ];
            }

            $subscriptionMissing = $subscriptionExpected && !$subscriptionFound;
            if (!$subscriptionMissing && $rows === []) {
                continue;
            }

            $this->output->section(self::botTitle($definition));
            $failed = true;

            if ($subscriptionMissing) {
                $this->components->error('Ожидаемая подписка на Webhook отсутствует.');
            }

            if ($typesMismatch) {
                $this->components->error('Типы событий подписки на Webhook не соответствуют настройкам.');
            }

            if ($rows !== []) {
                $this->table(['ID бота', 'Имя бота', 'Адрес', 'Создана'], $rows, tableStyle: 'box');
            }
        }

        if (!$failed) {
            $this->output->success('Все подписки в порядке.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
