<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Console\Kernel;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use TypeError;

final class ResolvesBotsTest extends TestCase
{
    public function testEmptyTokenListProducesConsoleException(): void
    {
        $this->setBots([self::MAIN => ['token' => null]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Нет ботов с настроенным токеном.');

        $this->command('max:debug')->run();
    }

    public function testInvalidConfigurationProducesConsoleException(): void
    {
        $this->config()->set('max-bot.bots', ['invalid']);

        try {
            $this->command('max:debug')->run();
            self::fail('Expected a console exception.');
        } catch (RuntimeException $exception) {
            self::assertInstanceOf(ConfigurationException::class, $exception->getPrevious());
        }
    }

    public function testMissingBotProducesConsoleException(): void
    {
        try {
            $this->command('max:debug', ['bot' => '999'])->run();
            self::fail('Expected a console exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('Bot 999 is not found.', $exception->getMessage());
            self::assertInstanceOf(BotNotFoundException::class, $exception->getPrevious());
        }
    }

    public function testMissingBotRendersWithoutTraceInConsole(): void
    {
        $app = $this->application();
        $kernel = new Kernel($app, $app->make(Dispatcher::class));
        $input = new ArrayInput(['command' => 'max:debug', 'bot' => '999']);
        $output = new BufferedOutput();

        self::assertSame(1, $kernel->handle($input, $output));

        $rendered = $output->fetch();
        self::assertStringContainsString('Bot 999 is not found.', $rendered);
        self::assertStringNotContainsString('Exception trace:', $rendered);
        self::assertStringNotContainsString('MaxMessenger\\Laravel\\', $rendered);
        self::assertStringNotContainsString('➜', $rendered);
    }

    public function testTypeErrorInBotListProducesConsoleException(): void
    {
        $this->setBots([self::MAIN => ['token' => 123]]);

        try {
            $this->command('max:debug')->run();
            self::fail('Expected a console exception.');
        } catch (RuntimeException $exception) {
            self::assertInstanceOf(TypeError::class, $exception->getPrevious());
            self::assertSame($exception->getPrevious()->getMessage(), $exception->getMessage());
        }
    }

    public function testTypeErrorInRequestedBotProducesConsoleException(): void
    {
        $this->setBots([self::MAIN => ['token' => 123]]);

        try {
            $this->command('max:debug', ['bot' => (string) self::MAIN])->run();
            self::fail('Expected a console exception.');
        } catch (RuntimeException $exception) {
            self::assertInstanceOf(TypeError::class, $exception->getPrevious());
            self::assertSame($exception->getPrevious()->getMessage(), $exception->getMessage());
        }
    }
}
