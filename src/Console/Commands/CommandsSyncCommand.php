<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Bot\Model\Request\BotCommand;
use MaxMessenger\Bot\Model\Request\BotCommandsPatch;
use MaxMessenger\Laravel\Console\Concerns\NormalizesCommands;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use Throwable;

use function count;
use function sprintf;

/**
 * Отправляет в МАКС список команд бота из конфигурации.
 */
final class CommandsSyncCommand extends Command
{
    use NormalizesCommands;
    use ResolvesBots;

    protected $description = 'Отправить в МАКС список команд бота из конфигурации';
    protected $signature = 'max:commands:sync
        {bot? : ID бота в МАКС}
        {--all : Для всех ботов}';

    public function handle(BotManagerService $manager, PackageConfig $config): int
    {
        $this->newLine();

        $failed = false;
        $updated = 0;
        foreach ($this->selectBots($manager, true) as $definition) {
            try {
                $commands = $definition->commands ?? $config->array('commands') ?? [];
                $commands = self::normalizeCommands($commands);
                $list = [];
                foreach ($commands as $name => $description) {
                    $list[] = BotCommand::make((string) $name, $description);
                }

                $api = $manager->api($definition->id);
                $serverCommands = self::mapServerCommands($api->getMyInfo()->getCommands() ?? []);
                if ($commands === $serverCommands) {
                    continue;
                }

                $api->editMyCommands(BotCommandsPatch::make($list));
            } catch (Throwable $exception) {
                $this->components->error(self::botTitle($definition) . $exception->getMessage());
                $failed = true;

                continue;
            }

            ++$updated;
            $message = $list === []
                ? 'Список команд очищен'
                : sprintf('Команд загружено: %d', count($list));
            $this->info(self::botTitle($definition) . $message);
        }

        $this->components->info(sprintf('Ботов обновлено: %d', $updated));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
