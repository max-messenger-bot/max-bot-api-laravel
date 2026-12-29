<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Testing\PendingCommand;
use MaxMessenger\Laravel\MaxBotServiceProvider;
use MaxMessenger\Laravel\Services\BotManagerService;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const FIRST = 101;
    protected const MAIN = 100;
    protected const SECOND = 102;
    protected const SECRET = 'secret_word';

    protected function application(): Application
    {
        self::assertNotNull($this->app);

        return $this->app;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function command(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        self::assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    protected function config(): Repository
    {
        return $this->application()->make(Repository::class);
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var Repository $config */
        $config = $app->make('config');
        $config->set('app.url', 'https://example.com');
        $config->set('max-bot.default', self::MAIN);
        $config->set('max-bot.bots', [
            ['id' => self::MAIN, 'token' => 'token-main', 'secret' => self::SECRET],
        ]);
        $config->set('max-bot.webhook.enabled', true);
        $config->set('max-bot.events', true);
        $config->set('max-bot.queue.enabled', false);
    }

    /**
     * @param Application $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [MaxBotServiceProvider::class];
    }

    protected function manager(): BotManagerService
    {
        return $this->application()->make(BotManagerService::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function messageCreated(string $text, int $userId = 42): array
    {
        return [
            'update_type' => 'message_created',
            'timestamp' => 1700000000000,
            'message' => [
                'sender' => [
                    'user_id' => $userId,
                    'first_name' => 'Ivan',
                    'is_bot' => false,
                    'last_activity_time' => 1700000000000,
                ],
                'recipient' => [
                    'chat_id' => 500,
                    'chat_type' => 'dialog',
                    'user_id' => 100,
                ],
                'timestamp' => 1700000000000,
                'body' => [
                    'mid' => 'mid.1',
                    'seq' => 1,
                    'text' => $text,
                ],
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $bots Настройки ботов по их идентификаторам.
     */
    protected function setBots(array $bots): void
    {
        $list = [];
        foreach ($bots as $id => $bot) {
            $list[] = ['id' => $id] + $bot;
        }
        $this->config()->set('max-bot.bots', $list);
    }
}
