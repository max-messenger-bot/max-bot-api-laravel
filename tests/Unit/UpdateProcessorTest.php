<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Error;
use Exception;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Event;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Events\UpdateReceived;
use MaxMessenger\Laravel\Exceptions\TemporaryFailureExceptionInterface;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Tests\Support\RetryableTestException;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Laravel\Update\UpdateProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class UpdateProcessorTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>|null, bool}>
     */
    public static function suppressionRules(): iterable
    {
        yield 'temporary failure with package defaults' => [null, false];
        yield 'empty list' => [[], false];
        yield 'no matching type' => [[Error::class], false];
        yield 'exact class' => [[RetryableTestException::class], true];
        yield 'ancestor class' => [[Exception::class], true];
        yield 'interface' => [[TemporaryFailureExceptionInterface::class], true];
        yield 'first matching suppression wins' => [[
            Error::class,
            RuntimeException::class,
            '!' . TemporaryFailureExceptionInterface::class,
        ], true];
        yield 'first matching negation wins' => [[
            '!' . TemporaryFailureExceptionInterface::class,
            RuntimeException::class,
        ], false];
    }

    public function testEventIsDispatchedOnlyWhenEnabled(): void
    {
        Event::fake([UpdateReceived::class]);
        $config = $this->config();
        $processor = $this->application()->make(UpdateProcessor::class);
        $update = Update::newFromData(self::messageCreated('hi'));

        $config->set('max-bot.events', null);
        $processor->handle(self::MAIN, $update);
        Event::assertNotDispatched(UpdateReceived::class);

        $config->set('max-bot.events', true);
        $processor->handle(self::MAIN, $update);
        Event::assertDispatchedTimes(UpdateReceived::class, 1);
    }

    public function testProcessingErrorIsPropagatedWithoutWrapping(): void
    {
        Max::fake();
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exception = new RuntimeException('Failed.');
        Event::listen(UpdateReceived::class, static function () use ($exception): void {
            throw $exception;
        });
        $processor = $this->application()->make(UpdateProcessor::class);

        try {
            $processor->handle(self::MAIN, Update::newFromData(self::messageCreated('hi')));
            self::fail('Expected the original processing error.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    /**
     * @param list<string>|null $rules
     */
    #[DataProvider('suppressionRules')]
    public function testProcessingErrorSuppression(?array $rules, bool $suppressed): void
    {
        Max::fake();
        $exception = new RetryableTestException('Try again later.');
        Event::listen(UpdateReceived::class, static fn() => throw $exception);
        if ($rules !== null) {
            $this->config()->set('max-bot.suppress_exceptions', $rules);
        }

        $this->config()->set('max-bot.logging.channel', null);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            $suppressed
                ? 'MAX bot update processing failed. Exception suppressed.'
                : 'MAX bot update processing failed. Exception propagated.',
            self::callback(static fn(array $context): bool => ($context['exception'] ?? null) === $exception),
        );
        $this->application()->instance(LoggerInterface::class, $logger);

        if (!$suppressed) {
            $this->expectExceptionObject($exception);
        }

        $this->application()->make(UpdateProcessor::class)->handle(
            self::MAIN,
            Update::newFromData(self::messageCreated('hi')),
        );
    }

    public function testTemporaryFailureIsLoggedAndPropagatedWithoutWrapping(): void
    {
        Max::fake();
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exception = new RetryableTestException('Try again later.');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'MAX bot update processing failed. Exception propagated.',
            self::callback(static function (array $context) use ($exception): bool {
                self::assertSame(self::MAIN, $context['bot']);
                self::assertIsFloat($context['duration']);
                self::assertGreaterThanOrEqual(0, $context['duration']);
                self::assertSame($exception, $context['exception']);

                return true;
            }),
        );
        $this->config()->set('max-bot.logging.channel', null);
        $this->application()->instance(LoggerInterface::class, $logger);
        Event::listen(UpdateReceived::class, static function () use ($exception): void {
            throw $exception;
        });
        $processor = $this->application()->make(UpdateProcessor::class);

        try {
            $processor->handle(self::MAIN, Update::newFromData(self::messageCreated('hi')));
            self::fail('Expected a temporary failure.');
        } catch (TemporaryFailureExceptionInterface $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testTemporaryFailureSurvivesLoggingError(): void
    {
        Max::fake();
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exception = new RetryableTestException('Try again later.');
        $loggingException = new RuntimeException('Logging failed.');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->willThrowException($loggingException);
        $this->config()->set('max-bot.logging.channel', null);
        $this->application()->instance(LoggerInterface::class, $logger);
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::identicalTo($loggingException));
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        Event::listen(UpdateReceived::class, static function () use ($exception): void {
            throw $exception;
        });
        $processor = $this->application()->make(UpdateProcessor::class);

        try {
            $processor->handle(self::MAIN, Update::newFromData(self::messageCreated('hi')));
            self::fail('Expected a temporary failure.');
        } catch (TemporaryFailureExceptionInterface $caught) {
            self::assertSame($exception, $caught);
        }
    }
}
