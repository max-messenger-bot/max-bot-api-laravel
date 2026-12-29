<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\ExecutableFinder;

use function dirname;
use function htmlspecialchars;
use function json_encode;
use function strlen;
use function substr_count;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

final class PollingToWebhookTest extends TestCase
{
    public function testForwardsFromApplicationSubdirectory(): void
    {
        $this->prepareCgi();
        $this->config()->set('app.url', 'https://example.com/sub/');
        $output = $this->forwardUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString("\r\n\r\n/max/webhook/100\n-----END OUTPUT-----", $output);
        self::assertStringContainsString('| HTTP 200', $output);
    }

    public function testForwardsJsonAndCgiEnvironment(): void
    {
        $this->prepareCgi();
        $this->config()->set('max-bot.webhook.url', 'https://local.example:8443/hooks');
        $this->config()->set('max-bot.types', ['message_created']);
        $body = json_encode(self::messageCreated('Привет'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $fake = Max::fake();
        $output = $this->forwardUpdates($fake, [self::messageCreated('Привет')]);

        self::assertStringContainsString(
            htmlspecialchars(json_encode([
                'method' => 'POST',
                'uri' => '/hooks/100',
                'host' => 'local.example:8443',
                'https' => 'on',
                'secret' => self::SECRET,
                'length' => (string) strlen($body),
                'body' => $body,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            $output,
        );

        $fake->assertSentCount(3);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->path === '/updates'
            && $request->query['limit'] === '1'
            && $request->query['types'] === 'message_created');
    }

    public function testRefusesActiveSubscriptions(): void
    {
        $this->prepareCgi();
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://example.com/hook', 'time' => 0],
                ],
            ]),
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Long Polling не работает.');

        try {
            $this->command('max:polling-to-webhook')->run();
        } finally {
            $fake->assertNotSent('GET /updates');
        }
    }

    public function testRefusesDisabledWebhookBeforeResolvingBot(): void
    {
        $this->setBots([]);
        $this->config()->set('max-bot.webhook.enabled', false);
        $fake = Max::fake();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Включите max-bot.webhook.enabled');

        try {
            $this->command('max:polling-to-webhook')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testRefusesMissingScriptBeforeResolvingBot(): void
    {
        $this->prepareCgi();
        $this->application()->usePublicPath(__DIR__ . '/nonexistent');
        $this->setBots([]);
        $fake = Max::fake();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Не найден HTTP-обработчик:');

        try {
            $this->command('max:polling-to-webhook')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testRefusesMissingSecretBeforePolling(): void
    {
        $this->prepareCgi();
        $this->setBots([self::MAIN => ['token' => 'token-main']]);
        $fake = Max::fake();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('не задано секретное слово Webhook');

        try {
            $this->command('max:polling-to-webhook')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testRefusesNonStringCgiArgumentsBeforeResolvingBot(): void
    {
        $this->prepareCgi();
        $this->setBots([]);
        $this->config()->set('max-bot.polling.php_cgi_args', ['-d', 256]);
        $fake = Max::fake();
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.polling.php_cgi_args must be a string');

        try {
            $this->command('max:polling-to-webhook')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testRefusesUnavailableExecutableBeforeResolvingBot(): void
    {
        $this->setBots([]);
        $this->config()->set('max-bot.polling.php_cgi', '/nonexistent/php-cgi');
        $fake = Max::fake();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('php-cgi недоступен для запуска');

        try {
            $this->command('max:polling-to-webhook')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testReportsHttpFailure(): void
    {
        $this->prepareCgi();
        $this->config()->set('max-bot.webhook.url', 'http://localhost/reject');
        $text = $this->forwardUpdates(Max::fake(), [self::messageCreated('first'), self::messageCreated('second')]);

        self::assertSame(2, substr_count($text, 'ERROR'));
        self::assertSame(2, substr_count($text, 'Webhook вернул HTTP 403.'));
        self::assertSame(2, substr_count($text, '| HTTP 403'));
    }

    public function testReportsNonZeroExitCodeAndContinues(): void
    {
        $this->prepareCgi();
        $this->config()->set('max-bot.webhook.url', 'http://localhost/fail');
        $text = $this->forwardUpdates(Max::fake(), [self::messageCreated('first'), self::messageCreated('second')]);

        self::assertSame(2, substr_count($text, 'CGI failure output.'));
        self::assertStringContainsString(
            "CGI failure output.\n-----BEGIN STDERR-----\nCGI error detail.\n-----END OUTPUT-----\n",
            $text,
        );
        self::assertSame(2, substr_count($text, 'php-cgi завершился с кодом 7.'));
        self::assertStringContainsString("php-cgi завершился с кодом 7.\nЗавершено за", $text);
        self::assertSame(2, substr_count($text, '| HTTP —'));
    }

    public function testReportsProcessingTimeAndHttpStatus(): void
    {
        $this->prepareCgi();
        $text = $this->forwardUpdates(Max::fake(), [self::messageCreated('hi'), self::messageCreated('again')]);

        self::assertMatchesRegularExpression('/\d{2}:\d{2}:\d{2} message_created\n\n-----BEGIN STDOUT-----/', $text);
        self::assertStringNotContainsString('-----BEGIN STDERR-----', $text);
        self::assertMatchesRegularExpression(
            '/-----END OUTPUT-----\nЗавершено за \d+\.\d{3} с \| HTTP 200/',
            $text,
        );
        self::assertMatchesRegularExpression('/HTTP 200\n\n\d{2}:\d{2}:\d{2} message_created/', $text);
    }

    public function testUsesConfiguredArgumentsWithSpaces(): void
    {
        $this->prepareCgi();
        $this->config()->set('max-bot.webhook.url', 'https://example.com/settings');
        $this->config()->set(
            'max-bot.polling.php_cgi_args',
            ['-d', 'memory_limit=192M', '-d', 'include_path=/path with spaces'],
        );
        $output = $this->forwardUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString(
            htmlspecialchars(json_encode([
                'memory_limit' => '192M',
                'include_path' => '/path with spaces',
            ], JSON_THROW_ON_ERROR)),
            $output,
        );
    }

    public function testUsesConfiguredExecutable(): void
    {
        $this->prepareCgi();
        $output = $this->forwardUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString('| HTTP 200', $output);
    }

    /**
     * @param list<array<string, mixed>> $updates
     */
    private function forwardUpdates(MaxFake $fake, array $updates): string
    {
        $stop = new RuntimeException('Stop bridge test.');
        $requests = 0;
        $fake->respond('GET /updates', FakeResponse::fromCallback(
            static function (RecordedRequest $request) use (&$requests, $updates, $stop): array {
                if (++$requests === 2) {
                    self::assertSame('10', $request->query['marker'] ?? null);

                    throw $stop;
                }

                return ['updates' => $updates, 'marker' => 10];
            },
        ));

        $output = new BufferedOutput();
        try {
            Artisan::call('max:polling-to-webhook', [], $output);
            self::fail('The bridge did not reach the next polling request.');
        } catch (RuntimeException $exception) {
            self::assertSame($stop, $exception);
        }

        return $output->fetch();
    }

    private function prepareCgi(): void
    {
        $bin = (new ExecutableFinder())->find('php-cgi');
        if ($bin === null) {
            self::markTestSkipped('php-cgi is required.');
        }
        $this->application()->usePublicPath(dirname(__DIR__) . '/Support/cgi');
        $this->config()->set('max-bot.polling.php_cgi', $bin);
    }
}
