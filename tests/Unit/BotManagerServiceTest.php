<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\Contract\MaxApiConfigInterface;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Laravel\Bot\BotDefinition;
use MaxMessenger\Laravel\Bot\BotRepositoryInterface;
use MaxMessenger\Laravel\Contracts\ApiClientConfiguratorInterface;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use stdClass;

use function print_r;
use function route;

final class BotManagerServiceTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidApiConfigurators(): iterable
    {
        yield 'integer' => [123];
        yield 'boolean' => [false];
        yield 'single service' => [stdClass::class];
        yield 'null element' => [[null]];
        yield 'integer element' => [[123]];
        yield 'nested list' => [[[]]];
        yield 'wrong service' => [[stdClass::class]];
    }

    /**
     * @return iterable<string, array{non-empty-string, mixed}>
     */
    public static function invalidRetrySettings(): iterable
    {
        yield 'scalar' => ['api.retry_attempts', 10];
        yield 'associative array' => ['api.retry_attempts', [1 => 10]];
        yield 'non-integer' => ['api.retry_attempts', ['fast']];
        yield 'zero' => ['api.post_retry_attempts', [0]];
        yield 'negative' => ['api.attachment_retry_attempts', [-1]];
    }

    public function testApiConfiguratorCanBeReplacedAtRuntime(): void
    {
        $manager = $this->manager();
        self::assertNull($manager->apiClientConfigurators);
        $configurator = self::createMock(ApiClientConfiguratorInterface::class);
        $configurator
            ->expects(self::once())->method('configureConfig')
            ->with(self::isInstanceOf(MaxApiConfig::class), self::MAIN);
        $configurator
            ->expects(self::once())->method('configureClient')
            ->with(self::isInstanceOf(MaxApiClient::class), self::MAIN);
        $manager->apiClientConfigurators = [$configurator];

        $manager->api();
    }

    public function testApiConfiguratorMustResolveToTheInterface(): void
    {
        $this->config()->set('max-bot.api.configurators', [stdClass::class]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.api.configurators');

        $this->manager()->api();
    }

    public function testApiConfiguratorRunsInOrderAndReadsConfigLazily(): void
    {
        $configurator = self::createMock(ApiClientConfiguratorInterface::class);
        $configured = null;
        $configurator
            ->expects(self::once())->method('configureConfig')
            ->with(self::isInstanceOf(MaxApiConfig::class), self::MAIN)
            ->willReturnCallback(static function (MaxApiConfig $config) use (&$configured): void {
                self::assertSame(10000, $config->getTimeout());
                $config->setTimeout(1234);
                $configured = $config;
            });
        $configurator
            ->expects(self::once())->method('configureClient')
            ->with(self::isInstanceOf(MaxApiClient::class), self::MAIN)
            ->willReturnCallback(static function (MaxApiClient $client) use (&$configured): void {
                self::assertNotNull($configured);
                self::assertSame(
                    $configured,
                    (new ReflectionProperty(MaxApiClient::class, 'config'))->getValue($client),
                );
                self::assertSame(1234, $configured->getTimeout());
            });
        $this->application()->instance('test.api.configurator', $configurator);
        $this->config()->set('max-bot.api.configurators', 123);
        $manager = $this->manager();
        self::assertNull($manager->apiClientConfigurators);
        $this->config()->set('max-bot.api.configurators', ['test.api.configurator']);

        self::assertSame($manager->api(), $manager->api());
    }

    public function testApiConfiguratorServiceIsResolvedLazilyForEachNewClient(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        /** @var list<ApiClientConfiguratorInterface> $created */
        $created = [];
        $this
            ->application()
            ->bind('test.api.configurator', function () use (&$created): ApiClientConfiguratorInterface {
                $configurator = self::createMock(ApiClientConfiguratorInterface::class);
                $configurator->expects(self::once())->method('configureConfig');
                $configurator->expects(self::once())->method('configureClient');
                $created[] = $configurator;

                return $configurator;
            });
        $this->config()->set('max-bot.api.configurators', ['test.api.configurator']);
        $manager = $this->manager();
        self::assertCount(0, $created);

        $manager->api(self::FIRST);
        $manager->api(self::FIRST);
        self::assertCount(1, $created);
        $manager->api(self::SECOND);
        self::assertCount(2, $created);
        self::assertNotSame($created[0], $created[1]);
        self::assertNull($manager->apiClientConfigurators);
    }

    public function testApiConfiguratorsRunInListOrder(): void
    {
        foreach ([false, true] as $runtime) {
            $calls = [];
            $configured = null;
            $configurators = [];
            foreach (['first', 'second'] as $name) {
                $configurator = self::createMock(ApiClientConfiguratorInterface::class);
                $configurator
                    ->expects(self::once())->method('configureConfig')
                    ->with(self::isInstanceOf(MaxApiConfig::class), self::MAIN)
                    ->willReturnCallback(static function (MaxApiConfig $config) use (
                        &$calls,
                        &$configured,
                        $name,
                    ): void {
                        self::assertSame($name === 'first' ? 10000 : 1234, $config->getTimeout());
                        $config->setTimeout($name === 'first' ? 1234 : 5678);
                        $configured = $config;
                        $calls[] = $name . '.config';
                    });
                $configurator
                    ->expects(self::once())->method('configureClient')
                    ->with(self::isInstanceOf(MaxApiClient::class), self::MAIN)
                    ->willReturnCallback(static function (MaxApiClient $client) use (
                        &$calls,
                        &$configured,
                        $name,
                    ): void {
                        self::assertNotNull($configured);
                        self::assertSame(5678, $configured->getTimeout());
                        self::assertSame(
                            $configured,
                            (new ReflectionProperty(MaxApiClient::class, 'config'))->getValue($client),
                        );
                        $calls[] = $name . '.client';
                    });
                $this->application()->instance('test.api.' . $name, $configurator);
                $configurators[] = $runtime && $name === 'first' ? $configurator : 'test.api.' . $name;
            }
            $this->application()->forgetInstance(BotManagerService::class);
            $manager = $this->manager();
            if ($runtime) {
                $manager->apiClientConfigurators = $configurators;
            } else {
                $this->config()->set('max-bot.api.configurators', $configurators);
            }

            self::assertSame($manager->api(), $manager->api());
            self::assertSame(['first.config', 'second.config', 'first.client', 'second.client'], $calls);
        }
    }

    public function testApiDoesNotCreateBot(): void
    {
        EchoHandler::reset();
        $this->setBots([
            self::MAIN => ['token' => 'token-main', 'secret' => self::SECRET, 'handlers' => [EchoHandler::class]],
        ]);
        $manager = $this->manager();

        $api = $manager->api();

        self::assertSame($api, $manager->api(self::MAIN));
        self::assertSame([], EchoHandler::configured());
        self::assertSame($api, $manager->bot()->getApiClient());
        self::assertSame([self::MAIN], EchoHandler::configured());
    }

    public function testApiDoesNotLoadDefinition(): void
    {
        $repository = self::createMock(BotRepositoryInterface::class);
        $repository->expects(self::once())->method('getToken')->with(self::MAIN)->willReturn('token-main');
        $repository->expects(self::never())->method('find');
        $repository->expects(self::never())->method('all');
        $this->application()->instance(BotRepositoryInterface::class, $repository);

        $manager = $this->manager();
        $fake = $manager->fake();
        $api = $manager->api(self::MAIN);

        self::assertSame($api, $manager->api(self::MAIN));
        $api->sendMessageToUser(1, 'test');
        $fake->assertSentCount(1);
    }

    public function testApiIsSharedWithBotCreatedFirst(): void
    {
        $manager = $this->manager();
        $bot = $manager->bot();

        self::assertSame($bot->getApiClient(), $manager->api());
    }

    public function testApiRejectsMissingToken(): void
    {
        $repository = self::createMock(BotRepositoryInterface::class);
        $repository->expects(self::once())->method('getToken')->with(self::MAIN)->willReturn(null);
        $repository->expects(self::never())->method('find');
        $repository->expects(self::never())->method('all');
        $this->application()->instance(BotRepositoryInterface::class, $repository);

        $this->expectException(BotNotFoundException::class);
        $this->expectExceptionMessage('Bot 100 is not found.');

        $this->manager()->api(self::MAIN);
    }

    public function testBotEntryMustBeAnArray(): void
    {
        $this->config()->set('max-bot.bots', ['invalid']);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.bots.0 must be an array.');

        $this->manager()->definitions();
    }

    public function testBotHandlerMustResolveToAnObject(): void
    {
        $this->config()->set('max-bot.handlers', [EchoHandler::class]);
        $this->application()->bind(EchoHandler::class, static fn(): string => 'invalid');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('must resolve to an object.');

        $this->manager()->bot();
    }

    public function testBotWithStringIdIsRejected(): void
    {
        $this->config()->set('max-bot.bots', [['id' => '100', 'token' => 'token-main']]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.bots.0.id');
        $this->manager()->definitions();
    }

    public function testBotWithoutIdIsSkipped(): void
    {
        $this->config()->set('max-bot.bots', [['token' => 'token-main']]);

        self::assertSame([], $this->manager()->definitions());
    }

    public function testBotWithoutSecretIsCreated(): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main']]);

        $manager = $this->manager();
        $bot = $manager->bot();

        self::assertSame($manager->api(), $bot->getApiClient());
        self::assertSame($bot, $manager->bot(self::MAIN));
    }

    public function testBotWithoutTokenIsReturned(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::FIRST => ['token' => null],
        ]);

        self::assertCount(2, $this->manager()->definitions());
        $definition = $this->manager()->find(self::FIRST);

        self::assertNotNull($definition);
        self::assertFalse($definition->hasToken());
    }

    public function testBotsAreSharedAcrossScopes(): void
    {
        EchoHandler::reset();
        $this->setBots([
            self::MAIN => ['token' => 'token-main', 'secret' => self::SECRET, 'handlers' => [EchoHandler::class]],
        ]);
        $manager = $this->manager();
        $bot = $manager->bot();
        $api = $manager->api();

        $this->application()->forgetScopedInstances();

        self::assertSame($manager, $this->manager());
        self::assertSame($bot, $this->manager()->bot(self::MAIN));
        self::assertSame($api, $this->manager()->api(self::MAIN));
        self::assertSame([self::MAIN], EchoHandler::configured());
    }

    public function testCachedInstancesDoNotReadDefinitions(): void
    {
        $repository = $this->createMock(BotRepositoryInterface::class);
        $repository
            ->expects(self::once())
            ->method('find')
            ->with(self::MAIN)
            ->willReturn(new BotDefinition(self::MAIN, 'token-main', self::SECRET));
        $repository->expects(self::once())->method('getToken')->with(self::MAIN)->willReturn('token-main');
        $repository->expects(self::never())->method('all');
        $this->application()->instance(BotRepositoryInterface::class, $repository);
        $this->config()->set('max-bot.default', self::MAIN);
        $manager = $this->manager();

        $api = $manager->api(self::MAIN);
        self::assertSame($api, $manager->api(self::MAIN));
        self::assertSame($api, $manager->api());

        $bot = $manager->bot(self::MAIN);
        self::assertSame($bot, $manager->bot(self::MAIN));
        self::assertSame($bot, $manager->bot());
        self::assertSame($api, $bot->getApiClient());
    }

    public function testConfiguratorReceivesDefinition(): void
    {
        EchoHandler::reset();
        $this->setBots([
            self::MAIN => ['token' => 'token-main', 'secret' => self::SECRET, 'handlers' => [EchoHandler::class]],
        ]);

        $this->manager()->bot();

        self::assertSame([self::MAIN], EchoHandler::configured());
    }

    public function testDefaultBotIsRequiredForOneActiveBot(): void
    {
        $this->config()->set('max-bot.default', null);
        $manager = $this->manager();
        self::assertInstanceOf(MaxApiClient::class, $manager->api(self::MAIN));

        $this->expectException(BotNotFoundException::class);
        $this->expectExceptionMessage(BotNotFoundException::defaultNotResolved()->getMessage());
        $manager->api();
    }

    public function testDefaultBotIsRequiredForSeveralBots(): void
    {
        $this->config()->set('max-bot.default', null);
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);

        $this->expectException(BotNotFoundException::class);
        $this->manager()->definition();
    }

    public function testDefaultBotIsTakenFromConfig(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $this->config()->set('max-bot.default', self::SECOND);

        self::assertSame(self::SECOND, $this->manager()->defaultId());
        self::assertSame(self::SECOND, $this->manager()->definition()->id);
    }

    public function testDefaultBotNotResolvedIsCachedWithinManager(): void
    {
        $repository = $this->createMock(BotRepositoryInterface::class);
        $repository->expects(self::never())->method('all');
        $this->application()->instance(BotRepositoryInterface::class, $repository);
        $manager = $this->manager();

        foreach ([null, self::MAIN] as $configuredId) {
            $this->config()->set('max-bot.default', $configuredId);
            try {
                $manager->defaultId();
                self::fail('The default bot must remain unresolved within the manager.');
            } catch (BotNotFoundException $exception) {
                self::assertSame(BotNotFoundException::defaultNotResolved()->getMessage(), $exception->getMessage());
            }
        }

        $this->application()->forgetInstance(BotManagerService::class);

        self::assertSame(self::MAIN, $this->manager()->defaultId());
    }

    public function testDefaultBotWithStringIdIsRejected(): void
    {
        $this->config()->set('max-bot.default', '100');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.default must be an integer or null.');
        $this->manager()->definition();
    }

    public function testDefinitionHidesSecrets(): void
    {
        $definition = $this->manager()->definition();

        self::assertSame(self::MAIN, $definition->id);
        self::assertSame('token-main', $definition->getToken());
        self::assertSame(self::SECRET, $definition->getSecret());
        self::assertStringNotContainsString('token-main', print_r($definition, true));
    }

    public function testDefinitionsAreCachedAcrossScopes(): void
    {
        $definitions = $this->manager()->definitions();
        $this->setBots([self::SECOND => ['token' => 'token-2']]);

        self::assertSame($definitions, $this->manager()->definitions());
        self::assertSame($definitions[0], $this->manager()->find(self::MAIN));

        $this->application()->forgetScopedInstances();

        self::assertSame($definitions, $this->manager()->definitions());
        self::assertSame(self::MAIN, $this->manager()->definition()->id);

        $this->config()->set('max-bot.default', self::SECOND);
        $this->application()->forgetInstance(BotManagerService::class);
        $this->application()->forgetInstance(BotRepositoryInterface::class);

        self::assertSame(self::SECOND, $this->manager()->definition()->id);
        self::assertNull($this->manager()->find(self::MAIN));
    }

    public function testEmptyApiConfiguratorListOverridesConfig(): void
    {
        $this->config()->set('max-bot.api.configurators', stdClass::class);
        $manager = $this->manager();
        $manager->apiClientConfigurators = [];

        self::assertInstanceOf(MaxApiClient::class, $manager->api());
    }

    public function testEmptyApiConfiguratorListRequiresNoServices(): void
    {
        $this->config()->set('max-bot.api.configurators', []);

        self::assertInstanceOf(MaxApiClient::class, $this->manager()->api());
    }

    public function testFakeClearsApiAndBotCaches(): void
    {
        $manager = $this->manager();
        $api = $manager->api();
        $bot = $manager->bot();

        $fake = $manager->fake();

        self::assertNotSame($api, $manager->api());
        self::assertNotSame($bot, $manager->bot());
        self::assertSame($manager->api(), $manager->bot()->getApiClient());
        $manager->api()->sendMessageToUser(1, 'test');
        $fake->assertMessageSent('test');
    }

    public function testFakeRecordsRequestsOfEachBot(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake();

        Max::viaBot(self::FIRST)->sendMessageToUser(1, 'one');
        Max::viaBot(self::SECOND)->sendMessageToChat(2, 'two');

        $fake->assertSentCount(2);
        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::FIRST && $request->getText() === 'one');
        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::SECOND && $request->query['chat_id'] === '2');
        $fake->assertMessageNotSent('three');
    }

    #[DataProvider('invalidApiConfigurators')]
    public function testInvalidApiConfiguratorsAreRejected(mixed $value): void
    {
        $this->config()->set('max-bot.api.configurators', $value);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.api.configurators');

        $this->manager()->api();
    }

    /**
     * @param non-empty-string $key
     */
    #[DataProvider('invalidRetrySettings')]
    public function testInvalidRetrySettingsAreRejected(string $key, mixed $value): void
    {
        $this->config()->set('max-bot.' . $key, $value);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.' . $key);
        $this->manager()->api();
    }

    public function testRetrySettingsAreApplied(): void
    {
        $defaults = (new MaxApiConfig())->getRetryAttempts();
        foreach ([
            [null, null, null, $defaults, $defaults, $defaults],
            [[10, 20], null, null, [10, 20], [10, 20], [10, 20]],
            [[10], [30, 40], [50], [10], [30, 40], [50]],
            [[10], [], [], [10], [], []],
            [[], null, null, [], [], []],
        ] as [$retry, $post, $attachment, $expectedRetry, $expectedPost, $expectedAttachment]) {
            $this->config()->set('max-bot.api.retry_attempts', $retry);
            $this->config()->set('max-bot.api.post_retry_attempts', $post);
            $this->config()->set('max-bot.api.attachment_retry_attempts', $attachment);
            $this->application()->forgetScopedInstances();
            $this->application()->forgetInstance(BotManagerService::class);

            $config = (new ReflectionProperty(MaxApiClient::class, 'config'))->getValue($this->manager()->api());

            self::assertInstanceOf(MaxApiConfigInterface::class, $config);
            self::assertSame($expectedRetry, $config->getRetryAttempts());
            self::assertSame($expectedPost, $config->getPostRetryAttempts());
            self::assertSame($expectedAttachment, $config->getAttachmentRetryAttempts());
        }
    }

    public function testSetDefaultIdOverridesConfiguredBotAndCanDisableDefault(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $manager = $this->manager();
        self::assertSame(self::MAIN, $manager->defaultId());

        $manager->setDefaultId(self::SECOND);

        self::assertSame(self::SECOND, $manager->defaultId());
        self::assertSame($manager->api(self::SECOND), $manager->api());

        $manager->setDefaultId(false);

        $this->expectException(BotNotFoundException::class);
        $this->expectExceptionMessage(BotNotFoundException::defaultNotResolved()->getMessage());
        $manager->api();
    }

    public function testSetDefaultIdResetsCacheAndReloadsConfig(): void
    {
        $manager = $this->manager();
        self::assertSame(self::MAIN, $manager->defaultId());

        $manager->setDefaultId(false);
        $manager->setDefaultId(null);
        $this->config()->set('max-bot.default', self::SECOND);

        self::assertSame(self::SECOND, $manager->defaultId());
    }

    public function testUnknownBotThrows(): void
    {
        $this->expectException(BotNotFoundException::class);
        $this->manager()->bot(999);
    }

    public function testWebhookUrl(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            7 => ['token' => 'token-3'],
        ]);

        self::assertSame('https://example.com/max/webhook/100', $this->manager()->webhookUrl(self::MAIN));
        self::assertSame('https://example.com/max/webhook/7', $this->manager()->webhookUrl(7));

        $this->config()->set('max-bot.webhook.url', 'https://tunnel.example.net/hook');
        self::assertSame('https://tunnel.example.net/hook/100', $this->manager()->webhookUrl(self::MAIN));
    }

    public function testWebhookUrlDoesNotReadDefinitionsForExplicitId(): void
    {
        $repository = $this->createMock(BotRepositoryInterface::class);
        $repository->expects(self::never())->method('find');
        $repository->expects(self::never())->method('all');
        $this->application()->instance(BotRepositoryInterface::class, $repository);

        self::assertSame('https://example.com/max/webhook/999', $this->manager()->webhookUrl(999));
    }

    public function testWebhookUrlMatchesRouteWhenPathIsEmpty(): void
    {
        $this->config()->set('max-bot.webhook.path', '');
        $this->config()->set('max-bot.webhook.url', null);

        self::assertSame(
            'https://example.com' . route('max-bot.webhook', ['bot' => self::MAIN], absolute: false),
            $this->manager()->webhookUrl(self::MAIN),
        );
    }

    public function testWebhookUrlTrimsBoundarySlashes(): void
    {
        $config = $this->config();
        $manager = $this->manager();
        $config->set('app.url', 'https://example.com/');
        self::assertSame('https://example.com/max/webhook/100', $manager->webhookUrl(self::MAIN));

        $config->set('max-bot.webhook.path', '/custom/webhook/');
        self::assertSame('https://example.com/custom/webhook/100', $manager->webhookUrl(self::MAIN));

        $config->set('max-bot.webhook.url', 'https://tunnel.example.net/hook/');
        self::assertSame('https://tunnel.example.net/hook/100', $manager->webhookUrl(self::MAIN));
    }

    public function testWebhookUrlUsesDefaultBot(): void
    {
        self::assertSame('https://example.com/max/webhook/100', $this->manager()->webhookUrl());
    }
}
