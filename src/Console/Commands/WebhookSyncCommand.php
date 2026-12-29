<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use MaxMessenger\Bot\Model\Request\SubscriptionRequestBody;
use MaxMessenger\Laravel\Bot\BotDefinition;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Console\Concerns\ResolvesUpdateTypes;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

use function str_starts_with;

/**
 * Синхронизирует подписки ботов на доставку событий через Webhook.
 */
final class WebhookSyncCommand extends Command
{
    use ResolvesBots;
    use ResolvesUpdateTypes;

    protected $description = 'Синхронизировать подписку бота МАКС на Webhook';
    protected $signature = 'max:webhook:sync
        {bot? : ID бота в МАКС}
        {--all : Синхронизировать подписки всех ботов}';

    public function handle(BotManagerService $manager, PackageConfig $config): int
    {
        $prefix = Str::beforeLast($manager->webhookUrl(1), '/') . '/';
        $this->newLine();
        $this->line('  <bg=blue;fg=white> ПРЕФИКС </> ' . OutputFormatter::escape($prefix));
        $this->newLine();
        if (!str_starts_with($prefix, 'https://')) {
            $this->components->error('❌ Адрес Webhook должен использовать протокол https.');

            return self::FAILURE;
        }

        $definitions = $this->selectBots($manager, true);

        $webhookEnabled = $config->boolean('webhook.enabled') ?? false;
        if (
            !$webhookEnabled
            && !$this->confirm(
                'Webhook отключён. Будут удалены подписки выбранных ботов на настроенные для них URL. Продолжить?',
            )
        ) {
            $this->components->info('⏹️ Синхронизация отменена.');

            return self::SUCCESS;
        }

        $failed = false;
        $rows = [];
        foreach ($definitions as $definition) {
            try {
                $status = $this->syncBot($manager, $config, $definition, $webhookEnabled);
            } catch (Throwable $exception) {
                $status = '❌ ' . $exception->getMessage();
                $failed = true;
            }

            $rows[] = [(string) $definition->id, $definition->name ?? '', $status];
        }

        $this->table(['ID бота', 'Имя бота', 'Статус'], $rows, tableStyle: 'box');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function syncBot(
        BotManagerService $manager,
        PackageConfig $config,
        BotDefinition $definition,
        bool $webhookEnabled,
    ): string {
        $operation = 'получения данных';
        try {
            $api = $manager->api($definition->id);
            $subscriptions = $api->getSubscriptions()->getSubscriptions();
            $operation = 'подготовки подписки';
            $botUrl = $manager->webhookUrl($definition->id);
            $existing = null;
            foreach ($subscriptions as $subscription) {
                if ($subscription->getUrl() === $botUrl) {
                    $existing = $subscription;

                    break;
                }
            }
            if (!$webhookEnabled || !$definition->hasSecret()) {
                if ($existing === null) {
                    return '✅ Подписка отсутствует';
                }

                $operation = 'удаления подписки';
                $api->unsubscribe($botUrl);

                $status = '🔴 Подписка удалена';
            } else {
                $operation = $existing === null ? 'добавления подписки' : 'обновления подписки';
                $types = $this->resolveUpdateTypes($definition, $config);
                $api->subscribe(new SubscriptionRequestBody($botUrl, $definition->getSecret(), $types));

                $status = $existing === null ? '🟢 Подписка добавлена' : '🔄 Подписка обновлена';
            }
        } catch (Throwable $exception) {
            throw new RuntimeException('Ошибка ' . $operation . ': ' . $exception->getMessage(), previous: $exception);
        }

        return $status;
    }
}
