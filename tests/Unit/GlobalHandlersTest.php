<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Container\Container;
use MaxMessenger\Bot\Contract\BotConfiguratorInterface;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class GlobalHandlersTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidHandlers(): iterable
    {
        yield 'scalar' => ['handler'];
        yield 'invalid element' => [[false]];
    }

    public function testGlobalHandlersPrecedeIndividualOrDefaultHandlersForEveryBot(): void
    {
        $configured = [];
        $handled = [];
        foreach (['global_first', 'global_second', 'individual', 'default'] as $name) {
            $this->application()->bind($name, function (Container $_app, array $parameters) use (
                $name,
                &$configured,
                &$handled,
            ): BotConfiguratorInterface {
                $botId = $parameters['botId'];
                self::assertIsInt($botId);
                self::assertArrayHasKey('botParams', $parameters);
                self::assertNull($parameters['botParams']);
                $handler = $this->createStub(BotConfiguratorInterface::class);
                $handler->method('configure')->willReturnCallback(static function (MaxBot $bot) use (
                    $name,
                    $botId,
                    &$configured,
                    &$handled,
                ): void {
                    $entry = $name . ':' . $botId;
                    $configured[] = $entry;
                    $bot->onPrepare(static function () use ($entry, &$handled): void {
                        $handled[] = $entry;
                    });
                });

                return $handler;
            });
        }
        $this->config()->set('max-bot.global_handlers', ['global_first', 'global_second']);
        $this->config()->set('max-bot.handlers', ['default']);
        $this->setBots([
            self::FIRST => ['token' => 'first', 'handlers' => ['individual']],
            self::SECOND => ['token' => 'second', 'handlers' => []],
            self::MAIN => ['token' => 'main', 'handlers' => null],
        ]);
        Max::fake();
        foreach ([self::FIRST, self::SECOND, self::MAIN] as $id) {
            $bot = $this->manager()->bot($id);
            self::assertSame($bot, $this->manager()->bot($id));
            $bot->handleUpdate(Update::newFromData(self::messageCreated('hi')));
        }

        $expected = [
            'global_first:101',
            'global_second:101',
            'individual:101',
            'global_first:102',
            'global_second:102',
            'global_first:100',
            'global_second:100',
            'default:100',
        ];
        self::assertSame($expected, $configured);
        self::assertSame($expected, $handled);
    }

    #[DataProvider('invalidHandlers')]
    public function testInvalidGlobalHandlersAreRejected(mixed $handlers): void
    {
        $this->config()->set('max-bot.global_handlers', $handlers);
        Max::fake();
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.global_handlers');

        $this->manager()->bot(self::MAIN);
    }
}
