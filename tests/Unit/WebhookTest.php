<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Connectors\SyncConnector;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Laravel\Events\UpdateReceived;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Jobs\ProcessUpdate;
use MaxMessenger\Laravel\Modules\HttpLogging\LoggingWebhookMiddleware;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\RetryableTestException;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

use function basename;
use function bin2hex;
use function file_get_contents;
use function glob;
use function json_encode;
use function random_bytes;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_THROW_ON_ERROR;

final class WebhookTest extends TestCase
{
    /**
     * @return iterable<string, array{bool}>
     */
    public static function retryModes(): iterable
    {
        yield 'direct' => [false];
        yield 'sync queue' => [true];
    }

    public function testEmptyBodyIsRejected(): void
    {
        $this->call('POST', '/max/webhook/100', [], [], [], [
            MaxBot::SECRET_SERVER_KEY => self::SECRET,
            MaxBot::CONTENT_TYPE_SERVER_KEY => 'application/json',
            MaxBot::CONTENT_LENGTH_SERVER_KEY => 1,
        ], '')->assertNotFound();
    }

    public function testInvalidHeadersAreRejected(): void
    {
        Bus::fake();
        $this->enableQueue();
        $content = json_encode(self::messageCreated('hi'), JSON_THROW_ON_ERROR);
        $headers = [
            MaxBot::SECRET_SERVER_KEY => self::SECRET,
            MaxBot::CONTENT_TYPE_SERVER_KEY => 'application/json',
            MaxBot::CONTENT_LENGTH_SERVER_KEY => strlen($content),
        ];

        foreach ([
            [MaxBot::CONTENT_TYPE_SERVER_KEY => 'text/plain'],
            [MaxBot::CONTENT_TYPE_SERVER_KEY => ''],
            [MaxBot::CONTENT_LENGTH_SERVER_KEY => ''],
            [MaxBot::CONTENT_LENGTH_SERVER_KEY => '0'],
            [MaxBot::CONTENT_LENGTH_SERVER_KEY => '-1'],
            [MaxBot::CONTENT_LENGTH_SERVER_KEY => strlen($content) + 1],
        ] as $invalidHeaders) {
            $this
                ->call('POST', '/max/webhook/100', [], [], [], $invalidHeaders + $headers, $content)
                ->assertNotFound();
        }

        Bus::assertNothingDispatched();
    }

    public function testInvalidUpdateJsonReturnsServerError(): void
    {
        Bus::fake();
        $this->enableQueue();

        $this->call('POST', '/max/webhook/100', [], [], [], [
            MaxBot::SECRET_SERVER_KEY => self::SECRET,
            MaxBot::CONTENT_TYPE_SERVER_KEY => 'application/json',
            MaxBot::CONTENT_LENGTH_SERVER_KEY => strlen('{not json'),
        ], '{not json')->assertStatus(500);

        $this->postUpdate('/max/webhook/100', ['foo' => 'bar'])->assertStatus(500);

        $update = self::messageCreated('hi');
        unset($update['timestamp']);

        $this->postUpdate('/max/webhook/100', $update)->assertStatus(500);

        foreach ([null, '1700000000000', 1.5, true, []] as $timestamp) {
            $update['timestamp'] = $timestamp;

            $this->postUpdate('/max/webhook/100', $update)->assertStatus(500);
        }

        foreach ([null, 123, false, []] as $type) {
            $update = self::messageCreated('hi');
            $update['update_type'] = $type;

            $this->postUpdate('/max/webhook/100', $update)->assertStatus(500);
        }

        foreach (['0', 'null', 'true', '"text"', '[]'] as $content) {
            $this->call('POST', '/max/webhook/100', [], [], [], [
                MaxBot::SECRET_SERVER_KEY => self::SECRET,
                MaxBot::CONTENT_TYPE_SERVER_KEY => 'application/json',
                MaxBot::CONTENT_LENGTH_SERVER_KEY => strlen($content),
            ], $content)->assertStatus(500);
        }

        Bus::assertNothingDispatched();
    }

    public function testLogWriteFailureIsReportedWithoutChangingWebhookResponse(): void
    {
        $storage = tempnam(sys_get_temp_dir(), 'max-webhook-');
        self::assertIsString($storage);

        try {
            $this->application()->useStoragePath($storage);
            $this->config()->set('max-bot.modules.http_logging.webhook_log_enabled', true);
            $exceptions = $this->createMock(ExceptionHandler::class);
            $exceptions
                ->expects(self::once())->method('report')
                ->with(self::isInstanceOf(RuntimeException::class))
                ->willThrowException(new RuntimeException('Cannot report log write failure.'));
            $this->application()->instance(ExceptionHandler::class, $exceptions);

            $this->postUpdate('/max/webhook/100', self::messageCreated('logged webhook'))->assertOk();
        } finally {
            unlink($storage);
        }
    }

    public function testLogsWebhookRequestsInSeparateFiles(): void
    {
        $storage = sys_get_temp_dir() . '/max-webhook-' . bin2hex(random_bytes(8));
        $this->application()->useStoragePath($storage);
        $directory = $storage . '/max/logs/webhooks';
        $uri = '/max/webhook/100';
        $update = self::messageCreated('logged webhook');
        $this->config()->set('max-bot.modules.http_logging.webhook_log_enabled', false);
        try {
            $this->postUpdate($uri, $update)->assertOk();
            self::assertDirectoryDoesNotExist($directory);

            $this->config()->set('max-bot.modules.http_logging.webhook_log_enabled', true);
            $this->postUpdate($uri, $update)->assertOk();
            $this->postUpdate($uri, $update, 'ab')->assertNotFound();
            $this->postUpdate($uri, $update, 'abc')->assertNotFound();

            $files = glob($directory . '/max_*_100_*.data');
            self::assertIsArray($files);
            self::assertCount(3, $files);
            $logs = '';
            foreach ($files as $file) {
                self::assertMatchesRegularExpression('/\Amax_[0-9]+_100_[0-9]{6}\.data\z/', basename($file));
                $data = file_get_contents($file);
                self::assertIsString($data);
                self::assertStringContainsString($uri, $data);
                self::assertStringContainsString('logged webhook', $data);
                self::assertStringNotContainsString(self::SECRET, $data);
                self::assertStringEndsWith("\n\n[EMPTY BODY]", $data);
                $logs .= $data;
            }
            self::assertStringContainsString("HTTP 200\n", $logs);
            self::assertStringContainsString("HTTP 404\n", $logs);
            self::assertStringContainsString("x-max-bot-api-secret: ***rd\n", $logs);
            self::assertStringContainsString("x-max-bot-api-secret: ab\n", $logs);
            self::assertStringContainsString("x-max-bot-api-secret: ***bc\n", $logs);
        } finally {
            (new Filesystem())->deleteDirectory($storage);
        }
    }

    #[TestWith(['0', '0'], 'zero ID')]
    #[TestWith(['0042', 'unknown'], 'invalid integer string')]
    public function testLogsWebhookRequestsWithValidatedBotIdInFileName(string $bot, string $expectedId): void
    {
        $storage = sys_get_temp_dir() . '/max-webhook-' . bin2hex(random_bytes(8));
        $this->application()->useStoragePath($storage);
        $this->config()->set('max-bot.modules.http_logging.webhook_log_enabled', true);

        try {
            $this->postUpdate('/max/webhook/' . $bot, self::messageCreated('logged webhook'))->assertNotFound();

            $files = glob($storage . '/max/logs/webhooks/*.data');
            self::assertIsArray($files);
            self::assertCount(1, $files);
            self::assertMatchesRegularExpression(
                '/\Amax_[0-9]+_' . $expectedId . '_[0-9]{6}\.data\z/',
                basename($files[0]),
            );
        } finally {
            (new Filesystem())->deleteDirectory($storage);
        }
    }

    public function testMultipleBotsRequireIdInUrl(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'secret' => 'secret_first'],
            self::SECOND => ['token' => 'token-2', 'secret' => 'secret_second'],
        ]);
        Bus::fake();
        $this->enableQueue();

        $this->postUpdate('/max/webhook', self::messageCreated('hi'), 'secret_first')->assertNotFound();
        $this->postUpdate('/max/webhook/101', self::messageCreated('hi'), 'secret_second')->assertNotFound();
        $this->postUpdate('/max/webhook/102', self::messageCreated('hi'), 'secret_second')->assertOk();

        Bus::assertDispatched(
            ProcessUpdate::class,
            static fn(ProcessUpdate $job): bool => $job->botId === self::SECOND,
        );
    }

    public function testNonNumericIdIsNotFound(): void
    {
        $this->postUpdate('/max/webhook/main', self::messageCreated('hi'))->assertNotFound();
        $this->postUpdate('/max/webhook/0', self::messageCreated('hi'))->assertNotFound();
    }

    public function testQueueDispatchFailureIsReportedAndAllowsRedelivery(): void
    {
        $this->enableQueue('redis');
        $failure = new RuntimeException('Queue is unavailable.');
        $attempts = 0;
        $bus = $this->createMock(BusDispatcher::class);
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            static function () use (&$attempts, $failure): void {
                if (++$attempts === 1) {
                    throw $failure;
                }
            },
        );
        $this->application()->instance(BusDispatcher::class, $bus);
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::identicalTo($failure));
        $this->application()->instance(ExceptionHandler::class, $exceptions);

        $update = self::messageCreated('hi');
        $this->postUpdate('/max/webhook/100', $update)->assertStatus(500);
        $this->postUpdate('/max/webhook/100', $update)->assertOk();
    }

    public function testQueuedJobHoldsRawData(): void
    {
        Bus::fake();
        $this->enableQueue('redis', 'max');
        $this->config()->set('max-bot.queue.tries', 4);
        $this->config()->set('max-bot.queue.timeout', 0);
        $this->config()->set('max-bot.queue.fail_on_timeout', false);

        $update = self::messageCreated('hi');
        $this->postUpdate('/max/webhook/100', $update)->assertOk();

        Bus::assertDispatched(
            ProcessUpdate::class,
            static fn(ProcessUpdate $job): bool
                => $job->botId === self::MAIN
                && $job->data === $update
                && $job->connection === 'redis'
                && $job->queue === 'max'
                && $job->tries === 4
                && $job->timeout === 0
                && !$job->failOnTimeout,
        );
    }

    public function testQueuedJobUsesDefaultsForMissingRetrySettings(): void
    {
        Bus::fake();
        $this->config()->set('max-bot.queue', ['enabled' => true]);

        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertOk();

        Bus::assertDispatched(
            ProcessUpdate::class,
            static fn(ProcessUpdate $job): bool
                => $job->tries === 11
                && $job->timeout === 60
                && $job->failOnTimeout
                && $job->backoff === [60, 150, 375, 938, 2344, 5859, 14648, 36621, 91553, 228882],
        );
    }

    public function testQueuedJobUsesSameDefaultsFromPackageConfig(): void
    {
        Bus::fake();
        $this->config()->set('max-bot.queue.enabled', true);

        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertOk();

        Bus::assertDispatched(
            ProcessUpdate::class,
            static fn(ProcessUpdate $job): bool
                => $job->tries === 11
                && $job->timeout === 60
                && $job->failOnTimeout
                && $job->backoff === [60, 150, 375, 938, 2344, 5859, 14648, 36621, 91553, 228882],
        );
    }

    public function testQueuedWebhookDoesNotCreateHandlers(): void
    {
        EchoHandler::reset();
        $this->setHandlers([EchoHandler::class]);
        Bus::fake();
        $this->enableQueue();

        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertOk();

        self::assertSame([], EchoHandler::configured());
        Bus::assertDispatchedTimes(ProcessUpdate::class, 1);
    }

    public function testRepeatedUpdateIsQueuedOnEachDelivery(): void
    {
        Bus::fake();
        $this->enableQueue();

        $update = self::messageCreated('hi');
        $this->postUpdate('/max/webhook/100', $update)->assertOk();
        $this->postUpdate('/max/webhook/100', $update)->assertOk();

        Bus::assertDispatchedTimes(ProcessUpdate::class, 2);
    }

    #[TestWith([new RuntimeException('Dispatch failed.'), 500])]
    #[TestWith([new RetryableTestException('Dispatch failed.'), 503])]
    public function testReportFailureDoesNotChangeDispatchFailureStatus(RuntimeException $exception, int $status): void
    {
        Max::fake();
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions
            ->expects(self::once())->method('report')->with(self::identicalTo($exception))
            ->willThrowException(new RuntimeException('Reporting failed.'));
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        Event::listen(UpdateReceived::class, static function () use ($exception): void {
            throw $exception;
        });

        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertStatus($status);
    }

    #[DataProvider('retryModes')]
    public function testRetryRequestReturnsServiceUnavailableAndAllowsRedelivery(bool $queued): void
    {
        Max::fake();
        $exception = new RetryableTestException('Try again later.');
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with($exception);
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        $this->config()->set('max-bot.queue.enabled', $queued);
        $this->config()->set('max-bot.queue.connection', 'sync');
        $attempts = 0;
        Event::listen(UpdateReceived::class, static function () use (&$attempts, $exception): void {
            if (++$attempts === 1) {
                throw $exception;
            }
        });

        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertStatus(503);
        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertOk();
        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertOk();

        self::assertSame(3, $attempts);
    }

    #[DataProvider('retryModes')]
    public function testServerErrorReturnsInternalServerErrorAndAllowsRedelivery(bool $queued): void
    {
        Max::fake();
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exception = new ServiceUnavailableHttpException(120, 'Maintenance.');
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::identicalTo($exception));
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        $this->config()->set('max-bot.queue.enabled', $queued);
        $this->config()->set('queue.default', 'inline');
        $this->config()->set('queue.connections.inline', ['driver' => 'test-inline']);
        $this->application()->make(QueueManager::class)->extend('test-inline', static fn() => new SyncConnector());
        $attempts = 0;
        Event::listen(UpdateReceived::class, static function () use (&$attempts, $exception): void {
            if (++$attempts === 1) {
                throw $exception;
            }
        });

        $this
            ->postUpdate('/max/webhook/100', self::messageCreated('hi'))
            ->assertStatus(500)
            ->assertContent('')
            ->assertHeaderMissing('Retry-After');
        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertOk();
        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'))->assertOk();

        self::assertSame(3, $attempts);
    }

    public function testSingleBotRequiresIdInUrl(): void
    {
        Bus::fake();
        $this->enableQueue();

        $this->postUpdate('/max/webhook', self::messageCreated('hi'))->assertNotFound();

        Bus::assertNothingDispatched();
    }

    public function testSyncHandlingRunsHandlersAndFiresEvent(): void
    {
        $this->setHandlers([EchoHandler::class]);
        Event::fake([UpdateReceived::class]);
        $fake = Max::fake();

        $this->postUpdate('/max/webhook/100', self::messageCreated('hello'))->assertOk();
        $this->postUpdate('/max/webhook/100', self::messageCreated('/start'))->assertOk();

        $fake->assertMessageSent('echo: hello');
        $fake->assertMessageSent('Привет!');
        Event::assertDispatched(
            UpdateReceived::class,
            static fn(UpdateReceived $event): bool
                => $event->botId === self::MAIN && $event->getUpdate()->getUpdateTypeRaw() === 'message_created',
        );
    }

    public function testUnknownBotOrBotWithoutSecretIsNotFound(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main', 'secret' => self::SECRET],
            self::FIRST => ['token' => 'token-2'],
        ]);

        $this->postUpdate('/max/webhook/999', self::messageCreated('hi'))->assertNotFound();
        $this->postUpdate('/max/webhook/101', self::messageCreated('hi'), '')->assertNotFound();
    }

    public function testWrongSecretIsNotFound(): void
    {
        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'), 'wrong_secret')->assertNotFound();
        $this->postUpdate('/max/webhook/100', self::messageCreated('hi'), null)->assertNotFound();
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->make(Repository::class)->set('max-bot.webhook.middleware', [LoggingWebhookMiddleware::class]);
    }

    private function enableQueue(?string $connection = null, ?string $queue = null): void
    {
        $config = $this->config();
        $config->set('max-bot.queue.enabled', true);
        $config->set('max-bot.queue.connection', $connection);
        $config->set('max-bot.queue.queue', $queue);
    }

    /**
     * @return TestResponse<*>
     */
    private function postUpdate(string $uri, array $data, ?string $secret = self::SECRET): TestResponse
    {
        return $this->postJson($uri, $data, $secret !== null ? [MaxBot::SECRET_HEADER => $secret] : []);
    }

    /**
     * @param class-string[] $handlers
     */
    private function setHandlers(array $handlers): void
    {
        $this->config()->set('max-bot.handlers', $handlers);
    }
}
