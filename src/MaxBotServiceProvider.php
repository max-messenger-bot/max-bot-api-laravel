<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel;

use Composer\InstalledVersions;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Laravel\Bot\BotRepositoryInterface;
use MaxMessenger\Laravel\Bot\ConfigBotRepository;
use MaxMessenger\Laravel\Bot\DatabaseBotRepository;
use MaxMessenger\Laravel\Console\Commands\BotsCommand;
use MaxMessenger\Laravel\Console\Commands\CommandsCheckCommand;
use MaxMessenger\Laravel\Console\Commands\CommandsSyncCommand;
use MaxMessenger\Laravel\Console\Commands\DebugCommand;
use MaxMessenger\Laravel\Console\Commands\MeCommand;
use MaxMessenger\Laravel\Console\Commands\PollCommand;
use MaxMessenger\Laravel\Console\Commands\PollingToWebhookCommand;
use MaxMessenger\Laravel\Console\Commands\TokensCheckCommand;
use MaxMessenger\Laravel\Console\Commands\WebhookCheckCommand;
use MaxMessenger\Laravel\Console\Commands\WebhookDeleteCommand;
use MaxMessenger\Laravel\Console\Commands\WebhookListCommand;
use MaxMessenger\Laravel\Console\Commands\WebhookSyncCommand;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Http\MiniApp\Middleware\MaxAppAuth;
use MaxMessenger\Laravel\Listeners\InitializeOctaneWorker;
use MaxMessenger\Laravel\Notifications\MaxChannel;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Services\MaxMultipartFormUploaderService;
use MaxMessenger\Laravel\Services\MaxService;
use MaxMessenger\Laravel\Services\MaxUploaderService;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Update\UpdateDispatcher;
use MaxMessenger\Laravel\Update\UpdateDispatcherInterface;
use Throwable;

use function class_exists;
use function count;
use function sprintf;

use const PHP_SAPI;

/**
 * Подключает пакет к приложению Laravel.
 */
final class MaxBotServiceProvider extends ServiceProvider
{
    public function boot(PackageConfig $config, EventDispatcher $events): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->publishes([
            __DIR__ . '/../config/max-bot.php' => $this->app->configPath('max-bot.php'),
        ], 'max-bot-config');

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('max.app.auth', MaxAppAuth::class);
        if (
            ($config->boolean('webhook.enabled') ?? false)
            && !($this->app instanceof CachesRoutes && $this->app->routesAreCached())
        ) {
            $router->group(['prefix' => $config->webhookPath()], function (): void {
                $this->loadRoutesFrom(__DIR__ . '/../routes/webhook.php');
            });
        }

        $this->callAfterResolving(ChannelManager::class, static function (ChannelManager $channels): void {
            $channels->extend('max', static fn(Container $app): MaxChannel => $app->make(MaxChannel::class));
        });

        $events->listen('Laravel\Octane\Events\WorkerStarting', InitializeOctaneWorker::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                BotsCommand::class,
                CommandsCheckCommand::class,
                CommandsSyncCommand::class,
                DebugCommand::class,
                MeCommand::class,
                PollCommand::class,
                PollingToWebhookCommand::class,
                TokensCheckCommand::class,
                WebhookCheckCommand::class,
                WebhookDeleteCommand::class,
                WebhookListCommand::class,
                WebhookSyncCommand::class,
            ]);
            $this->registerAbout($config);
        }
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/max-bot.php', 'max-bot');

        $this->app->singleton(PackageConfig::class);
        $this->app->singleton(BotRepositoryInterface::class, self::createBotRepository(...));
        $this->app->singleton(BotManagerService::class);
        $this->app->scoped(MaxMultipartFormUploaderService::class);
        $this->app->scoped(MaxService::class);
        $this->app->scoped(MaxUploaderService::class);
        $this->app->scoped(MaxApiClient::class, self::createMaxApiClient(...));
        $this->app->bind(UpdateDispatcherInterface::class, UpdateDispatcher::class);

        $this->registerLogger();
    }

    private static function createBotRepository(Container $app): BotRepositoryInterface
    {
        $source = $app->make(PackageConfig::class)->string('source');
        $class = match ($source) {
            'config' => ConfigBotRepository::class,
            'database' => DatabaseBotRepository::class,
            default => $source,
        };
        /** @var mixed $repository */
        $repository = $class !== null && $class !== '' ? $app->make($class) : null;
        if (!$repository instanceof BotRepositoryInterface) {
            throw new ConfigurationException(sprintf(
                'max-bot.source: expected "config", "database" or a binding resolving to %s.',
                BotRepositoryInterface::class,
            ));
        }

        return $repository;
    }

    private static function createMaxApiClient(Container $app): MaxApiClient
    {
        return $app->make(BotManagerService::class)->api();
    }

    private static function onOff(bool $value): string
    {
        return $value ? '<fg=green;options=bold>ENABLED</>' : '<fg=yellow;options=bold>DISABLED</>';
    }

    private function registerAbout(PackageConfig $config): void
    {
        if (PHP_SAPI !== 'cli' || !class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('MAX Bot', function () use ($config): array {
            try {
                $bots = (string) count($this->app->make(BotManagerService::class)->definitions());
            } catch (Throwable $exception) {
                $bots = '<fg=red>' . $exception->getMessage() . '</>';
            }

            return [
                'Version' => InstalledVersions::getPrettyVersion('max-messenger-bot/max-bot-api-laravel') ?? '',
                'SDK version' => InstalledVersions::getPrettyVersion('max-messenger-bot/max-bot-api-php') ?? '',
                'Config source' => $config->string('source') ?? '?',
                'Bots' => $bots,
                'Webhook' => self::onOff($config->boolean('webhook.enabled') ?? false),
                'Queue' => self::onOff($config->boolean('queue.enabled') ?? false),
            ];
        });
    }

    private function registerLogger(): void
    {
        $config = $this->app->make(Repository::class);
        if (!$config->has('logging.channels.max-bot')) {
            $config->set('logging.channels.max-bot', [
                'driver' => 'stack',
                'channels' => ['max-bot-all', 'max-bot-errors'],
                'ignore_exceptions' => true,
            ]);

            foreach (
                [
                    'max-bot-all' => ['', 7, 'debug', 'logs/max-bot.log'],
                    'max-bot-errors' => ['errors_', 30, 'error', 'logs/max-bot-errors.log'],
                ] as $name => [$prefix, $defaultDays, $defaultLevel, $path]
            ) {
                $channel = 'logging.channels.' . $name;
                if (!$config->has($channel)) {
                    $packageConfig ??= $this->app->make(PackageConfig::class);
                    $configPrefix = 'logging.' . $prefix;
                    $config->set($channel, [
                        'driver' => 'daily',
                        'path' => $this->app->storagePath($path),
                        'level' => $packageConfig->string($configPrefix . 'level') ?? $defaultLevel,
                        'days' => $packageConfig->nonNegativeInt($configPrefix . 'days') ?? $defaultDays,
                        'replace_placeholders' => true,
                    ]);
                }
            }
        }
    }
}
