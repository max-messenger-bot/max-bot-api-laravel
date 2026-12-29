<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use MaxMessenger\Bot\Contract\BotConfiguratorInterface;
use MaxMessenger\Laravel\Console\Concerns\NormalizesCommands;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use Throwable;

use function implode;
use function ksort;
use function mb_strlen;
use function mb_substr;
use function min;
use function sprintf;

/**
 * Показывает настройки и данные API ботов, сравнивает команды и проверяет принадлежность токена.
 */
final class MeCommand extends Command
{
    use NormalizesCommands;
    use ResolvesBots;

    protected $description = 'Показать информацию о боте МАКС';
    protected $signature = 'max:me
        {bot? : ID бота в МАКС}
        {--all : Для всех ботов}';

    public function handle(BotManagerService $manager, PackageConfig $config, Container $container): int
    {
        $definitions = $this->selectBots($manager);

        $this->output->title('Информация о ботах МАКС');

        $failed = false;
        foreach ($definitions as $definition) {
            $this->output->section(self::botTitle($definition));
            $subscribers = [];
            $configurators = [];
            foreach ($manager->handlersFor($definition) as $handlerId) {
                try {
                    /** @var mixed $handler */
                    $handler = $container->make($handlerId, [
                        'botId' => $definition->id,
                        'botParams' => $definition->params,
                    ]);
                } catch (Throwable $exception) {
                    $this->components->error(
                        sprintf('Не удалось создать обработчик %s: %s', $handlerId, $exception->getMessage()),
                    );
                    $failed = true;

                    continue;
                }

                if ($handler instanceof BotConfiguratorInterface) {
                    $configurators[] = $handlerId;
                } else {
                    $subscribers[] = $handlerId;
                }
            }

            $secretSuffix = '';
            if ($definition->hasSecret()) {
                $secret = $definition->getSecret();
                $length = min(4, mb_strlen($secret) - 1);
                $secretSuffix = '***' . ($length > 0 ? mb_substr($secret, -$length) : '');
            }
            $this->table(['Настройка', 'Значение'], [
                ['ID бота', (string) $definition->id],
                ['Имя бота', $definition->name ?? ''],
                ['Токен задан', $definition->hasToken() ? 'да' : 'нет'],
                ['Секретное слово', $definition->hasSecret() ? $secretSuffix : 'нет'],
                ['Адрес Webhook', $definition->hasSecret() ? $manager->webhookUrl($definition->id) : ''],
                ['Параметры заданы', $definition->params !== null ? 'да' : 'нет'],
                ['Подписчики', implode("\n", $subscribers) ?: 'нет'],
                ['Конфигураторы', implode("\n", $configurators) ?: 'нет'],
            ], tableStyle: 'box');

            $commands = false;
            try {
                $configuredCommands = $definition->commands ?? $config->array('commands') ?? [];
                $commands = self::normalizeCommands($configuredCommands);
                $this->showCommands('Команды в настройках', $commands);
            } catch (Throwable $exception) {
                $this->components->error($exception->getMessage());
                $failed = true;
            }

            if (!$definition->hasToken()) {
                continue;
            }

            $this->output->section('Данные API');
            try {
                $info = $manager->api($definition->id)->getMyInfo();
            } catch (Throwable $exception) {
                $this->components->error($exception->getMessage());
                $failed = true;

                continue;
            }

            $this->table(['Поле API', 'Значение'], [
                ['ID бота', (string) $info->getUserId()],
                ['Имя бота', $info->getFullName()],
                ['Username', $info->getUsername() ?? ''],
                ['Это бот', $info->isBot() ? 'да' : 'нет'],
                ['Описание', $info->getDescription() ?? ''],
                ['Аватар', $info->getAvatarUrl() ?? ''],
                ['Полный аватар', $info->getFullAvatarUrl() ?? ''],
                ['Последняя активность', $info->getLastActivityTime()?->format('Y-m-d H:i:s P') ?? ''],
            ], tableStyle: 'box');

            if ($commands !== false) {
                try {
                    $serverCommands = self::mapServerCommands($info->getCommands() ?? []);
                    if ($commands !== $serverCommands) {
                        $sortedCommands = $commands;
                        $sortedServerCommands = $serverCommands;
                        ksort($sortedCommands);
                        ksort($sortedServerCommands);
                        $reason = match (true) {
                            $sortedCommands === $sortedServerCommands => 'Некорректный порядок команд',
                            $serverCommands === [] => 'Команды не установлены',
                            $commands === [] => 'Ожидалось отсутствие команд',
                            default => 'Команды отличаются',
                        };
                        $this->components->warn($reason);
                        $this->showCommands('Команды на сервере', $serverCommands);
                    } else {
                        $this->components->info('Команды на сервере совпадают с настройками.');
                    }
                } catch (Throwable $exception) {
                    $this->components->error($exception->getMessage());
                    $failed = true;
                }
            }

            if ($definition->id !== $info->getUserId()) {
                $this->components->error(sprintf(
                    'Токен принадлежит другому боту: ID в настройках %d, ID бота в МАКС %d.',
                    $definition->id,
                    $info->getUserId(),
                ));
                $failed = true;
            }
        }

        $this->newLine();

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param (string|null)[] $commands
     */
    private function showCommands(string $title, array $commands): void
    {
        $this->output->section($title);
        if ($commands === []) {
            $this->line('Команд нет.');

            return;
        }

        $rows = [];
        foreach ($commands as $name => $description) {
            $rows[] = [(string) $name, $description];
        }
        $this->table(['Команда', 'Описание'], $rows, tableStyle: 'box');
    }
}
