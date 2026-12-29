<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Laravel\Bot\BotRepositoryInterface;
use MaxMessenger\Laravel\Bot\ConfigBotRepository;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\MaxBotServiceProvider;
use MaxMessenger\Laravel\Notifications\MaxChannel;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use stdClass;

use function var_export;

final class ServiceProviderTest extends TestCase
{
    public function testAboutCommandShowsPackage(): void
    {
        $this->config()->set('max-bot.queue', ['timeout' => 30]);

        $this
            ->command('about', ['--only' => 'max_bot'])
            ->expectsOutputToContain('MAX Bot')
            ->expectsOutputToContain('DISABLED')
            ->assertSuccessful();
    }

    public function testBootRegistersNotificationChannel(): void
    {
        $app = $this->application();
        $app->call([new MaxBotServiceProvider($app), 'boot']);

        self::assertInstanceOf(MaxChannel::class, $app->make(ChannelManager::class)->driver('max'));
    }

    public function testConfigCanBeCached(): void
    {
        $exported = var_export($this->config()->get('max-bot'), true);

        self::assertStringNotContainsString('Closure', $exported);
    }

    public function testCustomLogChannelConfigurationIsPreserved(): void
    {
        $channel = ['driver' => 'null'];
        $this->config()->set('logging.channels.max-bot', $channel);

        (new MaxBotServiceProvider($this->application()))->register();

        self::assertSame($channel, $this->config()->get('logging.channels.max-bot'));
    }

    public function testCustomLogLevelsAndRetentionAreApplied(): void
    {
        $this->config()->set('max-bot.logging.level', 'info');
        $this->config()->set('max-bot.logging.errors_level', 'critical');
        $this->config()->set('max-bot.logging.days', 10);
        $this->config()->set('max-bot.logging.errors_days', 60);
        $this->config()->set('logging.channels', []);

        (new MaxBotServiceProvider($this->application()))->register();

        self::assertSame('info', $this->config()->get('logging.channels.max-bot-all.level'));
        self::assertSame('critical', $this->config()->get('logging.channels.max-bot-errors.level'));
        self::assertSame(10, $this->config()->get('logging.channels.max-bot-all.days'));
        self::assertSame(60, $this->config()->get('logging.channels.max-bot-errors.days'));
    }

    public function testCustomRepositoryCanBeSelected(): void
    {
        $repository = new ConfigBotRepository($this->application()->make(PackageConfig::class));
        $this->application()->instance(ConfigBotRepository::class, $repository);
        $this->config()->set('max-bot.source', ConfigBotRepository::class);

        self::assertSame($repository, $this->application()->make(BotRepositoryInterface::class));
    }

    public function testCustomRepositoryCanBeSelectedByAlias(): void
    {
        $repository = new ConfigBotRepository($this->application()->make(PackageConfig::class));
        $this->application()->instance('custom-repository', $repository);
        $this->config()->set('max-bot.source', 'custom-repository');

        self::assertSame($repository, $this->application()->make(BotRepositoryInterface::class));
    }

    public function testDefaultLogChannelIsRegistered(): void
    {
        self::assertSame('max-bot', $this->config()->get('max-bot.logging.channel'));
        self::assertSame('stack', $this->config()->get('logging.channels.max-bot.driver'));
        self::assertTrue($this->config()->get('logging.channels.max-bot.ignore_exceptions'));
        self::assertSame(
            ['max-bot-all', 'max-bot-errors'],
            $this->config()->get('logging.channels.max-bot.channels'),
        );
        self::assertSame(
            $this->application()->storagePath('logs/max-bot.log'),
            $this->config()->get('logging.channels.max-bot-all.path'),
        );
        self::assertSame('debug', $this->config()->get('logging.channels.max-bot-all.level'));
        self::assertSame('daily', $this->config()->get('logging.channels.max-bot-all.driver'));
        self::assertSame(7, $this->config()->get('logging.channels.max-bot-all.days'));
        self::assertSame(
            $this->application()->storagePath('logs/max-bot-errors.log'),
            $this->config()->get('logging.channels.max-bot-errors.path'),
        );
        self::assertSame('error', $this->config()->get('logging.channels.max-bot-errors.level'));
        self::assertSame('daily', $this->config()->get('logging.channels.max-bot-errors.driver'));
        self::assertSame(30, $this->config()->get('logging.channels.max-bot-errors.days'));
    }

    public function testInvalidRepositoryBindingIsRejected(): void
    {
        $this->application()->instance(ConfigBotRepository::class, new stdClass());
        $this->config()->set('max-bot.source', ConfigBotRepository::class);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.source:');

        $this->application()->make(BotRepositoryInterface::class);
    }

    public function testInvalidSourcesAreRejected(): void
    {
        foreach ([null, '', [], ['config'], ['config', 'database'], 123, stdClass::class] as $source) {
            $this->config()->set('max-bot.source', $source);

            try {
                $this->application()->make(BotRepositoryInterface::class);
                self::fail('Invalid source was accepted.');
            } catch (ConfigurationException $exception) {
                self::assertStringContainsString('max-bot.source', $exception->getMessage());
            }
        }
    }

    public function testOctaneWorkerReusesLazilyCreatedBotsAcrossRequestContainers(): void
    {
        $app = $this->application();
        EchoHandler::reset();
        $this->config()->set('max-bot.handlers', [EchoHandler::class]);

        self::assertFalse($app->resolved(BotManagerService::class));

        $app->make(EventDispatcher::class)->dispatch('Laravel\Octane\Events\WorkerStarting');

        self::assertTrue($app->resolved(BotManagerService::class));
        self::assertSame([], EchoHandler::configured());

        $firstRequest = clone $app;
        $manager = $firstRequest->make(BotManagerService::class);
        $repository = $firstRequest->make(BotRepositoryInterface::class);
        $bot = $manager->bot(self::MAIN);
        $firstRequest->forgetScopedInstances();
        $firstRequest->flush();

        $secondRequest = clone $app;
        self::assertSame($manager, $secondRequest->make(BotManagerService::class));
        self::assertSame($repository, $secondRequest->make(BotRepositoryInterface::class));
        self::assertSame($bot, $secondRequest->make(BotManagerService::class)->bot(self::MAIN));
        self::assertSame([self::MAIN], EchoHandler::configured());
    }

    public function testPackageMigrationsRunWithArtisanMigrate(): void
    {
        $this->config()->set('database.default', 'testing');

        $this->command('migrate')->assertSuccessful();

        $schema = DB::connection()->getSchemaBuilder();
        self::assertTrue($schema->hasTable('max_bots'));
        self::assertTrue($schema->hasTable('max_update_logs'));
    }

    public function testQueuedUpdateIsHandledByJob(): void
    {
        $config = $this->config();
        $config->set('max-bot.queue.enabled', true);
        $config->set('max-bot.queue.connection', 'sync');
        $config->set('max-bot.handlers', [EchoHandler::class]);
        $fake = Max::fake();

        $this
            ->postJson('/max/webhook/100', self::messageCreated('queued'), [MaxBot::SECRET_HEADER => self::SECRET])
            ->assertOk();

        $fake->assertMessageSent('echo: queued');
    }

    public function testUnknownRepositoryBindingIsRejectedByContainer(): void
    {
        $this->config()->set('max-bot.source', 'unknown');

        $this->expectException(BindingResolutionException::class);

        $this->application()->make(BotRepositoryInterface::class);
    }

    public function testWebhookRoutesAreRegistered(): void
    {
        self::assertTrue(Route::has('max-bot.webhook'));
        self::assertFalse(Route::has('max-bot.webhook.single'));
    }
}
