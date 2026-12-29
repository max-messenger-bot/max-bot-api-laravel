<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use MaxMessenger\Bot\Contract\Http\HttpResponseInterface;
use MaxMessenger\Bot\Exception\MaxBot\Update\InvalidSecretException;
use MaxMessenger\Bot\Exception\Validation\RequiredFieldException;
use MaxMessenger\Bot\HttpClient\Exception\HttpResponse\Http\ServiceUnavailableException;
use MaxMessenger\Bot\HttpClient\MaxHttpClient;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Events\UpdateReceived;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Jobs\ProcessUpdate;
use MaxMessenger\Laravel\Modules\HttpLogging\LoggingWebhookMiddleware;
use MaxMessenger\Laravel\Modules\Logging\RetryLoggingApiClientConfigurator;
use MaxMessenger\Laravel\Services\SafeExceptionHandler;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Laravel\Update\UpdateProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

final class LoggingTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidBotSettings(): iterable
    {
        yield 'bot lookup' => ['max-bot.bots', 'max-bot.bots must be an array or null.'];
        yield 'API client' => ['max-bot.api.timeout', 'max-bot.api.timeout must be a non-negative integer or null.'];
    }

    /**
     * @return iterable<string, array{?string, string, ?string}>
     */
    public static function rejectedRequestBodies(): iterable
    {
        yield 'default' => [null, '{"foo":"bar"}', null];
        yield 'none' => ['none', '{"foo":"bar"}', null];
        yield 'raw' => ['raw', ' {"foo":"bar"} ', ' {"foo":"bar"} '];
        yield 'pretty' => ['pretty', '{"foo":"bar"}', "{\n    \"foo\": \"bar\"\n}"];
        yield 'malformed JSON' => ['pretty', '{"foo":', '{"foo":'];
    }

    #[DataProvider('invalidBotSettings')]
    public function testBotPreparationErrorsAreLoggedAsRejectedRequests(string $key, string $reason): void
    {
        $this->config()->set($key, 'invalid');
        $this->config()->set('max-bot.logging.channel', 'bot-log');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(
            'warning',
            'MAX Webhook request rejected.',
            self::callback(static function (array $context) use ($reason): bool {
                self::assertSame(404, $context['status']);
                self::assertInstanceOf(ConfigurationException::class, $context['exception']);
                self::assertSame($reason, $context['exception']->getMessage());

                return true;
            }),
        );
        $logs = $this->createMock(LogManager::class);
        $logs->expects(self::once())->method('channel')->with('bot-log')->willReturn($logger);
        $this->application()->instance(LogManager::class, $logs);

        $this
            ->postJson('/max/webhook/100', self::messageCreated('hi'), [MaxBot::SECRET_HEADER => self::SECRET])
            ->assertNotFound()
            ->assertContent('');
    }

    public function testLoggerUsesApplicationLoggerWhenChannelIsNull(): void
    {
        $this->config()->set('max-bot.logging.channel', null);
        $logger = self::createStub(LoggerInterface::class);
        $this->application()->instance(LoggerInterface::class, $logger);
        $config = $this->application()->make(PackageConfig::class);

        self::assertSame($logger, $config->getLogger());
        $this->config()->set('max-bot.logging.channel', 'another-channel');
        self::assertSame($logger, $config->getLogger());
    }

    public function testProcessingErrorsAreLoggedAndRethrown(): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exception = new RuntimeException('Handler failed.');
        Event::listen(UpdateReceived::class, static fn() => throw $exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'MAX bot update processing failed. Exception propagated.',
            self::callback(static function (array $context) use ($exception): bool {
                self::assertSame(self::MAIN, $context['bot']);
                self::assertSame($exception, $context['exception']);
                self::assertIsFloat($context['duration']);
                self::assertGreaterThanOrEqual(0, $context['duration']);

                return true;
            }),
        );
        $logs = $this->createMock(LogManager::class);
        $logs->expects(self::atLeastOnce())->method('channel')->with('max-bot')->willReturn($logger);
        $this->application()->instance(LogManager::class, $logs);

        $this->expectExceptionObject($exception);
        $this->application()->make(UpdateProcessor::class)->handle(
            self::MAIN,
            Update::newFromData(self::messageCreated('hi')),
        );
    }

    public function testProcessingResultLoggingFailureDoesNotFailCompletedJob(): void
    {
        $this->config()->set('max-bot.handlers', [EchoHandler::class]);
        $this->config()->set('max-bot.logging.channel', 'bot-log');
        $loggingException = new RuntimeException('Logging failed.');
        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())->method('info')->with('MAX bot update handled.')
            ->willThrowException($loggingException);
        $logger->expects(self::never())->method('error');
        $logs = $this->createMock(LogManager::class);
        $logs->expects(self::atLeastOnce())->method('channel')->with('bot-log')->willReturn($logger);
        $this->application()->instance(LogManager::class, $logs);
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::identicalTo($loggingException));
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        $resolved = 0;
        $this->application()->resolving(SafeExceptionHandler::class, static function () use (&$resolved): void {
            ++$resolved;
        });
        $processor = $this->application()->make(UpdateProcessor::class);
        self::assertFalse($this->application()->resolved(SafeExceptionHandler::class));
        $fake = Max::fake();

        $queueJob = $this->createMock(Job::class);
        $queueJob->expects(self::never())->method('fail');
        $job = new ProcessUpdate(self::MAIN, self::messageCreated('hi'));
        $job->setJob($queueJob)->handle($processor);

        $fake->assertMessageSent('echo: hi');
        self::assertSame(1, $resolved);
    }

    public function testReceivingUpdateDoesNotLogAtInfoLevel(): void
    {
        Bus::fake();
        $this->config()->set('max-bot.queue.enabled', true);
        $update = self::messageCreated('hi');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');
        $logs = self::createStub(LogManager::class);
        $logs->method('channel')->willReturnMap([['max-bot', $logger]]);
        $this->application()->instance(LogManager::class, $logs);

        $this->postJson('/max/webhook/100', $update, [MaxBot::SECRET_HEADER => self::SECRET])->assertOk();

        Bus::assertDispatchedTimes(ProcessUpdate::class, 1);
    }

    #[DataProvider('rejectedRequestBodies')]
    public function testRejectedRequestBodyLogging(?string $mode, string $body, ?string $expected): void
    {
        if ($mode !== null) {
            $this->config()->set('max-bot.webhook.log_body', $mode);
        }
        $this->config()->set('max-bot.webhook.log_channel', 'security');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(
            'warning',
            'MAX Webhook request rejected.',
            self::callback(static function (array $context) use ($expected): bool {
                if ($expected === null) {
                    self::assertArrayNotHasKey('body', $context);
                } else {
                    self::assertSame($expected, $context['body']);
                }

                return true;
            }),
        );
        $logs = $this->createMock(LogManager::class);
        $logs->expects(self::once())->method('channel')->with('security')->willReturn($logger);
        $this->application()->instance(LogManager::class, $logs);

        $this->call('POST', '/max/webhook/0', content: $body)->assertNotFound();
    }

    public function testRejectedRequestLoggingFailureIsReported(): void
    {
        $this->config()->set('max-bot.webhook.log_channel', 'security');
        $loggingException = new RuntimeException('Logging failed.');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->willThrowException($loggingException);
        $logs = $this->createMock(LogManager::class);
        $logs->expects(self::atLeastOnce())->method('channel')->with('security')->willReturn($logger);
        $this->application()->instance(LogManager::class, $logs);
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::identicalTo($loggingException));
        $this->application()->instance(ExceptionHandler::class, $exceptions);

        $this->postJson('/max/webhook/0', self::messageCreated('hi'))->assertNotFound();
    }

    public function testRejectedRequestsUseConfiguredChannelAndLevel(): void
    {
        $this->manager()->api();
        $this->config()->set('max-bot.webhook.log_channel', 'security');
        $this->config()->set('max-bot.webhook.log_level', 'notice');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(
            'notice',
            'MAX Webhook request rejected.',
            self::callback(static function (array $context): bool {
                self::assertSame('100', $context['bot']);
                self::assertSame('POST /max/webhook/100', $context['request']);
                self::assertSame('127.0.0.1', $context['ip']);
                self::assertSame(404, $context['status']);
                self::assertInstanceOf(InvalidSecretException::class, $context['exception']);
                self::assertSame('Invalid Secret.', $context['exception']->getMessage());

                return true;
            }),
        );
        $logs = $this->createMock(LogManager::class);
        $logs->expects(self::once())->method('channel')->with('security')->willReturn($logger);
        $this->application()->instance(LogManager::class, $logs);

        $this
            ->postJson('/max/webhook/100', self::messageCreated('hi'), [MaxBot::SECRET_HEADER => 'wrong_secret'])
            ->assertNotFound();
    }

    public function testRejectedRequestsUseGeneralChannelByDefault(): void
    {
        $this->config()->set('max-bot.logging.channel', 'bot-log');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->with(
            'warning',
            'MAX Webhook request rejected.',
            self::callback(static function (array $context): bool {
                self::assertSame(500, $context['status']);
                self::assertInstanceOf(RequiredFieldException::class, $context['exception']);
                self::assertSame('The "update_type" field cannot be null.', $context['exception']->getMessage());

                return true;
            }),
        );
        $logs = $this->createMock(LogManager::class);
        $logs->expects(self::once())->method('channel')->with('bot-log')->willReturn($logger);
        $this->application()->instance(LogManager::class, $logs);

        $this
            ->postJson('/max/webhook/100', ['foo' => 'bar'], [MaxBot::SECRET_HEADER => self::SECRET])
            ->assertStatus(500);
    }

    public function testRequestLoggingFailurePreservesTheWebhookResponse(): void
    {
        $failure = new RuntimeException('Storage is unavailable.');
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::identicalTo($failure));
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        $app = $this->createMock(Application::class);
        $app->expects(self::once())->method('storagePath')->with('max/logs/webhooks')->willThrowException($failure);
        $request = Request::create('/max/webhook/100', 'POST');
        $response = new Response('', 202);

        $this->config()->set('max-bot.modules.http_logging.webhook_log_enabled', true);
        $logging = new LoggingWebhookMiddleware($app, $this->application()->make(PackageConfig::class));

        self::assertSame($response, $logging->handle($request, static fn(): Response => $response));
    }

    #[TestWith([false], 'warning is logged')]
    #[TestWith([true], 'logging failure is reported')]
    public function testRetryContinuesAfterLoggingWarning(bool $loggingFails): void
    {
        $this->config()->set('max-bot.api.retry_attempts', [1]);
        $this->config()->set('max-bot.logging.channel', null);
        $logger = $this->createMock(LoggerInterface::class);
        $warning = $logger->expects(self::once())->method('warning')->with(
            'MAX bot 100: ' . MaxHttpClient::class . '::doRequest will be retried.',
            self::callback(static function (array $context): bool {
                self::assertInstanceOf(ServiceUnavailableException::class, $context['exception']);

                return true;
            }),
        );
        $this->application()->instance(LoggerInterface::class, $logger);
        if ($loggingFails) {
            $loggingException = new RuntimeException('Logging failed.');
            $warning->willThrowException($loggingException);
            $exceptions = $this->createMock(ExceptionHandler::class);
            $exceptions->expects(self::once())->method('report')->with(self::identicalTo($loggingException));
            $this->application()->instance(ExceptionHandler::class, $exceptions);
        }
        $attempts = 0;
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(static function () use (&$attempts): array|HttpResponseInterface {
                if (++$attempts === 1) {
                    return MaxFake::createJsonResponse(['message' => 'Unavailable'], 503);
                }

                return ['user_id' => 1, 'first_name' => 'Fake bot', 'is_bot' => true, 'last_activity_time' => 1];
            }),
        ]);
        $config = $this->application()->make(PackageConfig::class);
        $configurators = $loggingFails
            ? ($config->strings('api.configurators') ?? [])
            : [new RetryLoggingApiClientConfigurator($config)];
        $this->manager()->apiClientConfigurators = [...$configurators, $fake];

        $this->manager()->api()->getMyInfo();

        $fake->assertSentCount(2);
    }

    public function testSafeExceptionHandlerRendersToConsoleWhenReportingFails(): void
    {
        $failure = new RuntimeException('Operation failed.');
        $output = new BufferedOutput();
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions
            ->expects(self::once())->method('report')->with(self::identicalTo($failure))
            ->willThrowException(new RuntimeException('Reporting failed.'));
        $exceptions->expects(self::never())->method('renderForConsole');
        $this->application()->instance(ExceptionHandler::class, $exceptions);

        $handler = $this->application()->make(SafeExceptionHandler::class);
        $handler->report($failure);
        $handler->renderForConsole($output, $failure);

        self::assertStringContainsString('Operation failed.', $output->fetch());
    }
}
