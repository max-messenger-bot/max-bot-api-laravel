<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Manual\Providers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use MaxMessenger\Laravel\Events\UpdateReceived;

/**
 * Записывает входящие события МАКС в журнал тестового приложения.
 */
final class UpdateLoggingServiceProvider extends ServiceProvider
{
    public function boot(Dispatcher $events): void
    {
        $events->listen(UpdateReceived::class, static function (UpdateReceived $event): void {
            Log::info('MAX update received.', [
                'bot' => $event->botId,
                'update' => $event->getUpdate()->getRawData(),
            ]);
        });
    }
}
