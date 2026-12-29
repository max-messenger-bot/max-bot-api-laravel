<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Listeners;

use Illuminate\Contracts\Container\Container;
use MaxMessenger\Laravel\Services\BotManagerService;

/**
 * Инициализирует интеграцию пакета при запуске воркера Octane.
 */
final readonly class InitializeOctaneWorker
{
    public function __construct(
        private Container $app,
    ) {}

    /**
     * Создаёт менеджер ботов в контейнере приложения.
     */
    public function handle(): void
    {
        $this->app->make(BotManagerService::class);
    }
}
