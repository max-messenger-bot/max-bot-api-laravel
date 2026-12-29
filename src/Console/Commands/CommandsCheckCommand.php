<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Laravel\Console\Concerns\NormalizesCommands;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use Throwable;

use function ksort;

/**
 * Показывает ботов, команды которых в МАКС отличаются от настроек.
 */
final class CommandsCheckCommand extends Command
{
    use NormalizesCommands;
    use ResolvesBots;

    protected $description = 'Показать ботов, команды которых в МАКС отличаются от настроек';
    protected $signature = 'max:commands:check
        {bot? : ID бота в МАКС}';

    public function handle(BotManagerService $manager, PackageConfig $config): int
    {
        $rows = [];
        foreach ($this->getDefinitions($manager, true) as $definition) {
            try {
                $commands = $definition->commands ?? $config->array('commands') ?? [];
                $commands = self::normalizeCommands($commands);
                $info = $manager->api($definition->id)->getMyInfo();
                $serverCommands = self::mapServerCommands($info->getCommands() ?? []);
            } catch (Throwable $exception) {
                $this->components->error(self::botTitle($definition) . $exception->getMessage());

                continue;
            }

            if ($commands !== $serverCommands) {
                ksort($commands);
                ksort($serverCommands);
                $reason = match (true) {
                    $commands === $serverCommands => 'Некорректный порядок команд',
                    $serverCommands === [] => 'Команды не установлены',
                    $commands === [] => 'Ожидалось отсутствие команд',
                    default => 'Команды отличаются',
                };
                $rows[] = [(string) $definition->id, $definition->name ?? '', $reason];
            }
        }

        if ($rows !== []) {
            $this->table(['ID бота', 'Имя бота', 'Причина'], $rows, tableStyle: 'box');
        } else {
            $this->output->success('Команды всех доступных ботов совпадают с настройками.');
        }

        return $rows !== [] ? self::FAILURE : self::SUCCESS;
    }
}
