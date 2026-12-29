<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Config\Repository;
use MaxMessenger\Bot\Contract\BotConfiguratorInterface;
use MaxMessenger\Bot\Exception\MaxBot\HandlerConfigurationException;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\MaxBot\Attribute\OnMessageCreated;
use MaxMessenger\Bot\MaxBot\Attribute\RegisterAfter;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;

use function array_column;
use function array_map;
use function intdiv;

final class HandlerDefinitionTest extends TestCase
{
    public function testHandlerRegistrationErrorIdentifiesBotAndContainerBinding(): void
    {
        $handler = new class {
            #[OnMessageCreated]
            #[RegisterAfter('missing')]
            public function handle(): void {}
        };
        $this->application()->bind('shop.handler', static fn(): object => $handler);
        $this->config()->set('max-bot.handlers', ['shop.handler']);

        try {
            $this->manager()->bot();
            self::fail('Handler registration must fail.');
        } catch (ConfigurationException $exception) {
            self::assertStringContainsString('MAX bot 100, handler "shop.handler"', $exception->getMessage());
            $previous = $exception->getPrevious();
            self::assertInstanceOf(HandlerConfigurationException::class, $previous);
            self::assertStringContainsString('missing()', $previous->getMessage());
        }
    }

    public function testHandlersFollowSdkRegistrationOrder(): void
    {
        $handler = new class {
            #[OnMessageCreated]
            #[RegisterAfter('prepare')]
            public function handle(MessageCreatedEvent $event): void
            {
                $event->reply('second');
            }

            #[OnMessageCreated]
            public function prepare(MessageCreatedEvent $event): false
            {
                $event->reply('first');

                return false;
            }
        };
        $this->application()->bind('shop.handler', static fn(): object => $handler);
        $this->config()->set('max-bot.handlers', ['shop.handler']);
        $fake = Max::fake();

        $this->manager()->bot()->handleUpdate(Update::newFromData(self::messageCreated('hello')));

        self::assertSame(
            ['first', 'second'],
            array_map(static fn(RecordedRequest $request): ?string => $request->getText(), $fake->messages()),
        );
    }

    public function testHandlersReceiveCurrentBotIdParamsAndOtherDependencies(): void
    {
        DefinitionHandler::$received = [];
        DefinitionConfigurator::$configured = [];
        $this->config()->set('max-bot.global_handlers', [DefinitionHandler::class]);
        $this->setBots([
            self::FIRST => [
                'token' => 'first',
                'handlers' => [DefinitionConfigurator::class],
                'params' => ['shop' => 'first'],
            ],
            self::SECOND => ['token' => 'second', 'handlers' => [DefinitionConfigurator::class], 'params' => false],
        ]);
        Max::fake();

        $this->manager()->bot(self::FIRST);
        $this->manager()->bot(self::SECOND);

        $configured = DefinitionConfigurator::configured();
        $received = DefinitionHandler::received();
        self::assertSame([self::FIRST, self::SECOND], array_column($configured, 'botId'));
        self::assertSame([['shop' => 'first'], false], array_column($configured, 'botParams'));
        foreach ($received as $index => $current) {
            self::assertSame($configured[intdiv($index, 2)], ['botId' => $current[0], 'botParams' => $current[1]]);
            self::assertSame($this->config(), $current[2]);
        }
        self::assertCount(4, $received);
    }

    public function testMeCommandResolvesAndClassifiesHandlersWithoutConfiguringBots(): void
    {
        DefinitionHandler::$received = [];
        DefinitionConfigurator::$configured = [];
        $this->application()->bind('global.configurator', DefinitionConfigurator::class);
        $this->application()->bind('shop.handler', DefinitionHandler::class);
        $this->application()->bind('shop.configurator', DefinitionConfigurator::class);
        $this->config()->set('max-bot.global_handlers', [DefinitionHandler::class, 'global.configurator']);
        $this->setBots([
            self::FIRST => ['token' => null, 'handlers' => ['shop.handler', 'shop.configurator']],
            self::SECOND => ['token' => null, 'handlers' => []],
        ]);

        $this
            ->command('max:me', ['--all' => true])
            ->expectsTable(['Настройка', 'Значение'], [
                ['ID бота', '101'],
                ['Имя бота', ''],
                ['Токен задан', 'нет'],
                ['Секретное слово', 'нет'],
                ['Адрес Webhook', ''],
                ['Параметры заданы', 'нет'],
                ['Подписчики', DefinitionHandler::class . "\nshop.handler"],
                ['Конфигураторы', "global.configurator\nshop.configurator"],
            ], tableStyle: 'box')
            ->expectsTable(['Настройка', 'Значение'], [
                ['ID бота', '102'],
                ['Имя бота', ''],
                ['Токен задан', 'нет'],
                ['Секретное слово', 'нет'],
                ['Адрес Webhook', ''],
                ['Параметры заданы', 'нет'],
                ['Подписчики', DefinitionHandler::class],
                ['Конфигураторы', 'global.configurator'],
            ], tableStyle: 'box')
            ->assertSuccessful();

        $received = DefinitionHandler::received();
        self::assertSame(
            [self::FIRST, self::FIRST, self::FIRST, self::FIRST, self::SECOND, self::SECOND],
            array_column($received, 0),
        );
        foreach ($received as [, $botParams, $config]) {
            self::assertNull($botParams);
            self::assertSame($this->config(), $config);
        }
        self::assertSame([], DefinitionConfigurator::configured());
    }
}

class DefinitionHandler
{
    /**
     * @var list<array{int, mixed, Repository}>
     */
    public static array $received = [];

    /**
     * @psalm-suppress PossiblyUnusedMethod Создаётся контейнером.
     */
    public function __construct(int $botId, mixed $botParams, Repository $config)
    {
        self::$received[] = [$botId, $botParams, $config];
    }

    /**
     * @return list<array{int, mixed, Repository}>
     */
    public static function received(): array
    {
        return self::$received;
    }
}

final class DefinitionConfigurator extends DefinitionHandler implements BotConfiguratorInterface
{
    /**
     * @var list<array{botId: int, botParams: mixed}>
     */
    public static array $configured = [];

    /**
     * @psalm-suppress PossiblyUnusedMethod Создаётся контейнером.
     */
    public function __construct(
        private readonly int $botId,
        private readonly mixed $botParams,
        Repository $config,
    ) {
        parent::__construct($botId, $botParams, $config);
    }

    public function configure(MaxBot $bot): void
    {
        self::$configured[] = ['botId' => $this->botId, 'botParams' => $this->botParams];
    }

    /**
     * @return list<array{botId: int, botParams: mixed}>
     */
    public static function configured(): array
    {
        return self::$configured;
    }
}
