<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Laravel\Services\BotManagerService;
use Throwable;

/**
 * Показывает настроенных ботов.
 */
final class BotsCommand extends Command
{
    protected $description = 'Показать настроенных ботов МАКС';
    protected $signature = 'max:bots';

    public function handle(BotManagerService $manager): int
    {
        try {
            $defaultId = $manager->defaultId();
        } catch (Throwable) {
            $defaultId = null;
        }

        $rows = [];
        foreach ($manager->definitions() as $definition) {
            $rows[] = [
                (string) $definition->id,
                $definition->name ?? '',
                $definition->hasToken() ? 'да' : 'нет',
                $definition->hasSecret() ? 'да' : 'нет',
                $definition->id === $defaultId ? 'да' : 'нет',
            ];
        }

        if ($rows === []) {
            $this->components->info('Боты не настроены');
        } else {
            $headers = ['ID бота', 'Имя бота', 'Токен задан', 'Секретное слово', 'По умолчанию'];
            $this->table($headers, $rows, tableStyle: 'box');
        }

        return self::SUCCESS;
    }
}
