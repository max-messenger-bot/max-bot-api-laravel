<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Services\BotManagerService;
use Symfony\Component\Console\Exception\RuntimeException;
use Throwable;

use function Laravel\Prompts\select;

/**
 * Удаляет выбранные подписки конкретного бота на Webhook.
 */
final class WebhookDeleteCommand extends Command
{
    use ResolvesBots;

    protected $description = 'Удалить подписки бота МАКС на Webhook';
    protected $signature = 'max:webhook:delete
        {bot? : ID бота в МАКС}';

    public function handle(BotManagerService $manager): int
    {
        $definition = $this->selectBot($manager);

        $this->output->section(self::botTitle($definition));
        $operation = 'получения подписок';
        try {
            $api = $manager->api($definition->id);
            while (true) {
                $operation = 'получения подписок';
                $options = ['exit' => 'Выход без удаления'];
                foreach ($api->getSubscriptions()->getSubscriptions() as $subscription) {
                    $url = $subscription->getUrl();
                    $options[$url] = $url;
                }
                if ($options === ['exit' => 'Выход без удаления']) {
                    $this->components->info('✅ Подписок нет.');

                    return self::SUCCESS;
                }
                $operation = 'выбора подписки';
                $url = (string) select('Выберите подписку для удаления', $options, default: 'exit');
                if ($url === 'exit') {
                    return self::SUCCESS;
                }
                if ($url === '') {
                    throw new RuntimeException('Адрес подписки не может быть пустым.');
                }
                if (!$this->confirm('Удалить подписку ' . $url . '?')) {
                    continue;
                }

                $operation = 'удаления подписки';
                $api->unsubscribe($url);
                $this->components->info('🗑️ Подписка удалена: ' . $url);
            }
        } catch (Throwable $exception) {
            $this->components->error(
                '❌ Ошибка ' . $operation . ': ' . $exception->getMessage(),
            );

            return self::FAILURE;
        }
    }
}
