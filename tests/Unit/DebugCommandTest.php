<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Laravel\Console\Commands\DebugCommand;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function json_decode;
use function preg_match;
use function strpos;
use function substr;

use const JSON_THROW_ON_ERROR;

final class DebugCommandTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, string|null}>
     */
    public static function eventTypes(): iterable
    {
        yield 'all by default' => [[], null];
        yield 'selected types' => [['message_created', 'message_callback'], 'message_created,message_callback'];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function outputModes(): iterable
    {
        yield 'decorated' => [true];
        yield 'plain' => [false];
    }

    public function testRefusesWhenWebhookIsActive(): void
    {
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://example.com/max/webhook/100', 'time' => 0],
                ],
            ]),
        ]);

        try {
            $this->command('max:debug', ['bot' => '100'])->run();
            self::fail('Long Polling started with an active Webhook.');
        } catch (ConsoleRuntimeException $exception) {
            self::assertStringContainsString('Long Polling не работает.', $exception->getMessage());
        }

        $fake->assertSentCount(1);
        $fake->assertNotSent('GET /updates');
    }

    /**
     * @param list<string> $types
     */
    #[DataProvider('eventTypes')]
    public function testTypesAreIndependentOfConfiguration(array $types, ?string $expected): void
    {
        $this->config()->set('max-bot.types', ['bot_started']);
        $this->setBots([self::MAIN => ['token' => 'token-main', 'types' => ['bot_stopped']]]);
        $fake = Max::fake([
            'GET /updates' => FakeResponse::fromCallback(static function (RecordedRequest $_request): never {
                throw new RuntimeException('Stop debug test.');
            }),
        ]);
        $command = $this->application()->make(DebugCommand::class);
        $command->setLaravel($this->application());

        try {
            $command->run(new ArrayInput(['bot' => '100', '--types' => $types]), new BufferedOutput());
            self::fail('The debug loop did not request updates.');
        } catch (RuntimeException $exception) {
            self::assertSame('Stop debug test.', $exception->getMessage());
        }

        $fake->assertSentCount(2);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->path === '/updates' && ($request->query['types'] ?? null) === $expected);
    }

    #[DataProvider('outputModes')]
    public function testUpdateDataIsPrintedLiterally(bool $decorated): void
    {
        $update = self::messageCreated(
            '<info>text</info> <fg=red>red</> <href=https://example.com>link</> '
            . "Привет \\ path\n\x1b[31m\x1b]52;c;YQ==\x07\r\t\x08\x7f\u{009b}31m\u{009d}52;c;YQ==\u{009c}",
        );
        $update['update_type'] = "<fg=red>unknown</>\x1b[31m\n\r\x07\x7f\u{009b}31m";
        $requests = 0;
        $fake = Max::fake([
            'GET /updates' => FakeResponse::fromCallback(
                static function (RecordedRequest $_request) use (&$requests, $update): array {
                    if (++$requests === 2) {
                        throw new RuntimeException('Stop debug test.');
                    }

                    return ['updates' => [$update], 'marker' => 10];
                },
            ),
        ]);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
        $command = $this->application()->make(DebugCommand::class);
        $command->setLaravel($this->application());

        try {
            $command->run(new ArrayInput(['bot' => '100']), $output);
            self::fail('The debug loop did not reach the second request.');
        } catch (RuntimeException $exception) {
            self::assertSame('Stop debug test.', $exception->getMessage());
        }

        $contents = $output->fetch();
        $jsonStart = strpos($contents, '{');
        self::assertNotFalse($jsonStart);
        $json = substr($contents, $jsonStart);
        self::assertSame($update, json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0, preg_match('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', $json));
        self::assertStringContainsString('<fg=red>unknown</>', substr($contents, 0, $jsonStart));
        self::assertStringContainsString(
            '<fg=red>unknown</>\\u001b[31m\\n\\r\\u0007\\u007f\\u009b31m',
            $contents,
        );
        $fake->assertSentCount(3);
    }
}
