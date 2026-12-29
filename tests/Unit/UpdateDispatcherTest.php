<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Events\UpdateReceived;
use MaxMessenger\Laravel\Exceptions\TemporaryFailureExceptionInterface;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Jobs\ProcessUpdate;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\RetryableTestException;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Laravel\Update\UpdateDispatcher;
use MaxMessenger\Laravel\Update\UpdateDispatcherInterface;
use MaxMessenger\Laravel\Update\UpdateProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use TypeError;

use function count;

final class UpdateDispatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function processingErrors(): iterable
    {
        yield 'runtime error' => [new RuntimeException('Failed.')];
        yield 'type error' => [new TypeError('Failed.')];
        yield 'HTTP 403' => [new HttpException(403, 'Forbidden.')];
        yield 'HTTP 503' => [new HttpException(503, 'Unavailable.')];
        yield 'console error' => [new ConsoleRuntimeException('Failed.', 422)];
    }

    /**
     * @return iterable<string, array{
     *     0: Throwable,
     *     1: list<non-negative-int>,
     *     2: list<non-negative-int>,
     *     3: bool,
     *     4?: bool,
     * }>
     */
    public static function queuedProcessingErrors(): iterable
    {
        yield 'temporary' => [new RetryableTestException('Try again later.'), [7, 21], [7, 21], false];
        yield 'temporary without pauses' => [new RetryableTestException('Try again later.'), [], [0, 0], false];
        yield 'suppressed by default' => [new TypeError('Failed.'), [7, 21], [], true];
        yield 'other failure with suppression disabled' => [
            new HttpException(503, 'Unavailable.'),
            [7, 21],
            [7, 21],
            false,
            false,
        ];
    }

    #[DataProvider('processingErrors')]
    public function testProcessingErrorIsPropagatedWithoutWrapping(Throwable $exception): void
    {
        Max::fake();
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::never())->method('report');
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        $attempts = 0;
        Event::listen(UpdateReceived::class, static function () use (&$attempts, $exception): void {
            if (++$attempts === 1) {
                throw $exception;
            }
        });
        $dispatcher = $this->application()->make(UpdateDispatcherInterface::class);
        $update = Update::newFromData(self::messageCreated('hi'));

        try {
            $dispatcher->dispatch(self::MAIN, $update);
            self::fail('Expected the original processing error.');
        } catch (Throwable $caught) {
            self::assertSame($exception, $caught);
        }

        $dispatcher->dispatch(self::MAIN, $update);
        self::assertSame(2, $attempts);
    }

    public function testQueueWithoutEnabledProcessesUpdatesInline(): void
    {
        Bus::fake();
        $fake = Max::fake();
        $this->config()->set('max-bot.queue', ['timeout' => 30]);
        $this->config()->set('max-bot.handlers', [EchoHandler::class]);

        $this->application()->make(UpdateDispatcherInterface::class)->dispatch(
            self::MAIN,
            Update::newFromData(self::messageCreated('hi')),
        );

        $fake->assertMessageSent('echo: hi');
        Bus::assertNothingDispatched();
    }

    /**
     * @param list<non-negative-int> $backoff
     * @param list<non-negative-int> $delays
     */
    #[DataProvider('queuedProcessingErrors')]
    public function testQueueWorkerRetriesPropagatedFailures(
        Throwable $exception,
        array $backoff,
        array $delays,
        bool $suppressed,
        bool $useDefaultRules = true,
    ): void {
        Max::fake();
        if (!$useDefaultRules) {
            $this->config()->set('max-bot.suppress_exceptions', []);
        }

        $this->config()->set('database.connections.update_queue', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->config()->set('queue.connections.update_queue', [
            'driver' => 'database',
            'connection' => 'update_queue',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
        $this->config()->set('max-bot.queue.enabled', true);
        $this->config()->set('max-bot.queue.connection', 'update_queue');
        $this->config()->set('max-bot.queue.tries', 3);
        $this->config()->set('max-bot.queue.backoff', $backoff);
        DB::connection('update_queue')->getSchemaBuilder()->create('jobs', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $attempts = 0;
        $failures = [];
        Event::listen(UpdateReceived::class, static function () use (&$attempts, $exception): void {
            ++$attempts;

            throw $exception;
        });
        Event::listen(JobFailed::class, static function (JobFailed $event) use (&$failures): void {
            $failures[] = $event->exception;
        });
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::exactly($suppressed ? 0 : 1 + count($delays)))->method('report')->with($exception);
        $this->application()->instance(ExceptionHandler::class, $exceptions);

        $this->freezeTime();
        try {
            $dispatcher = $this->application()->make(UpdateDispatcherInterface::class);
            $dispatcher->dispatch(self::MAIN, Update::newFromData(self::messageCreated('hi')));
            $worker = $this->application()->make('queue.worker');
            self::assertInstanceOf(Worker::class, $worker);
            $options = new WorkerOptions(sleep: 0);
            $worker->runNextJob('update_queue', 'default', $options);

            foreach ($delays as $index => $delay) {
                self::assertSame([], $failures);
                if ($delay > 0) {
                    $this->travel($delay - 1)->seconds();
                    $worker->runNextJob('update_queue', 'default', $options);
                    self::assertSame($index + 1, $attempts);
                    $this->travel(1)->second();
                }
                $worker->runNextJob('update_queue', 'default', $options);
                self::assertSame($index + 2, $attempts);
            }

            self::assertSame([$exception], $failures);
            self::assertSame(1 + count($delays), $attempts);
            self::assertSame(0, DB::connection('update_queue')->table('jobs')->count());
        } finally {
            $this->travelBack();
        }
    }

    public function testQueuedUpdateReachesProcessor(): void
    {
        $fake = Max::fake();
        $this->config()->set('max-bot.queue.enabled', true);
        $this->config()->set('max-bot.queue.connection', 'sync');
        $this->config()->set('max-bot.handlers', [EchoHandler::class]);
        $received = [];
        Event::listen(UpdateReceived::class, static function (UpdateReceived $event) use (&$received): void {
            $received[] = $event;
        });
        $dispatcher = $this->application()->make(UpdateDispatcherInterface::class);
        $update = Update::newFromData(self::messageCreated('hi'));

        $dispatcher->dispatch(self::MAIN, $update);
        self::assertCount(1, $received);
        self::assertSame(self::MAIN, $received[0]->botId);
        self::assertSame($update->getRawData(), $received[0]->update->getRawData());
        $fake->assertMessageSent('echo: hi');
    }

    public function testQueuedUpdateUsesConfiguredConnectionAndQueue(): void
    {
        $bus = Bus::fake();
        $this->config()->set('max-bot.queue.enabled', true);
        $this->config()->set('max-bot.queue.connection', 'redis');
        $this->config()->set('max-bot.queue.queue', 'max-updates');
        $app = $this->application();
        $dispatcher = new UpdateDispatcher($app->make(UpdateProcessor::class), $app->make(PackageConfig::class), $bus);
        $update = Update::newFromData(self::messageCreated('hi'));

        $dispatcher->dispatch(self::MAIN, $update);

        $bus->assertDispatched(ProcessUpdate::class, static function (ProcessUpdate $job) use ($update): bool {
            self::assertSame(self::MAIN, $job->botId);
            self::assertSame($update->getRawData(), $job->data);
            self::assertSame('redis', $job->connection);
            self::assertSame('max-updates', $job->queue);
            self::assertFalse($job->afterCommit);

            return true;
        });
    }

    public function testRetryRequestIsPropagatedWithoutWrappingAndAllowsRedelivery(): void
    {
        Max::fake();
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exception = new RetryableTestException('Try again later.');
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::never())->method('report');
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        $attempts = 0;
        Event::listen(UpdateReceived::class, static function () use (&$attempts, $exception): void {
            if (++$attempts === 1) {
                throw $exception;
            }
        });
        $dispatcher = $this->application()->make(UpdateDispatcherInterface::class);
        $update = Update::newFromData(self::messageCreated('hi'));

        try {
            $dispatcher->dispatch(self::MAIN, $update);
            self::fail('Expected a retry request.');
        } catch (TemporaryFailureExceptionInterface $caught) {
            self::assertSame($exception, $caught);
        }

        $dispatcher->dispatch(self::MAIN, $update);
        self::assertSame(2, $attempts);
    }
}
