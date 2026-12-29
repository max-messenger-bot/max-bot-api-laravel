<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Error;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Models\UpdateLog;
use MaxMessenger\Laravel\Modules\UpdateLog\UpdateLogConfigurator;
use MaxMessenger\Laravel\Services\SafeExceptionHandler;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class UpdateLogTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidRetentionDays(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'string' => ['30'];
        yield 'boolean' => [false];
        yield 'array' => [[]];
    }

    /**
     * @return iterable<string, array{list<string>|null, list<string>}>
     */
    public static function loggingTypes(): iterable
    {
        yield 'all' => [null, ['message_created', 'future_update']];
        yield 'none' => [[], []];
        yield 'known' => [['message_created'], ['message_created']];
        yield 'unknown' => [['future_update'], ['future_update']];
    }

    /**
     * @return iterable<string, array{int|null, int}>
     */
    public static function retentionPeriods(): iterable
    {
        yield 'default' => [null, 30];
        yield 'configured default' => [30, 30];
        yield 'custom' => [7, 7];
    }

    public function testConfiguredBotLogsKnownUnknownAndRejectedUpdatesWithoutStoppingHandlers(): void
    {
        $this->config()->set('max-bot.handlers', [UpdateLogConfigurator::class, EchoHandler::class]);
        $fake = Max::fake();
        $bot = $this->manager()->bot(self::MAIN);
        $message = self::messageCreated('Привет');
        $message['extra'] = ['enabled' => false, 'value' => null, 'items' => []];
        $unknown = ['update_type' => 'future_update', 'timestamp' => 1795900000123];
        $invalid = ['update_type' => 'message_created', 'timestamp' => 1795900000456];

        self::assertTrue($bot->handleUpdate(Update::newFromData($message)));
        self::assertFalse($bot->handleUpdate(Update::newFromData($unknown)));
        self::assertFalse($bot->handleUpdate(Update::newFromData($invalid)));
        $fake->assertMessageSent('echo: Привет');

        $records = UpdateLog::query()->orderBy('id')->get();
        self::assertCount(3, $records);
        foreach ([$message, $unknown, $invalid] as $index => $data) {
            $record = $records[$index];
            $update = Update::newFromData($data);
            self::assertSame(self::MAIN, $record->bot_id);
            self::assertSame($update->getUpdateTypeRaw(), $record->update_type);
            self::assertSame($update->getTimestampRaw(), $record->timestamp);
            self::assertSame($data, $record->data);
            self::assertInstanceOf(Carbon::class, $record->created_at);
            self::assertArrayNotHasKey('updated_at', $record->getAttributes());
        }
        self::assertSame('custom_max_update_logs', (new UpdateLog())->getTable());
        self::assertSame('update_log', (new UpdateLog())->getConnectionName());
    }

    public function testConstructorUsesProvidedConfigAndBotId(): void
    {
        $config = new PackageConfig($this->config(), $this->application());
        $this->config()->set('max-bot.modules.update_log.types', ['future_update']);
        $configurator = new UpdateLogConfigurator($config, 7000000000);
        $bot = $this->bot();
        $configurator->configure($bot);
        $data = ['update_type' => 'future_update', 'timestamp' => 1795900000123];

        $bot->handleUpdate(Update::newFromData(self::messageCreated('hi')));
        $bot->handleUpdate(Update::newFromData($data));

        $record = UpdateLog::query()->sole();
        self::assertSame(7000000000, $record->bot_id);
        self::assertSame($data, $record->data);
    }

    public function testDatabaseFailureIsReportedWithoutStoppingPreviousFilterOrHandlers(): void
    {
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions
            ->expects(self::once())->method('report')->with(self::isInstanceOf(QueryException::class))
            ->willThrowException(new Error('Reporting failed.'));
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        $resolved = 0;
        $this->application()->resolving(SafeExceptionHandler::class, static function () use (&$resolved): void {
            ++$resolved;
        });
        $bot = $this->bot();
        $called = false;
        $bot->setUpdateFilter(static function () use (&$called): bool {
            $called = true;

            return true;
        });
        $handled = false;
        $bot->onMessageCreated(static function () use (&$handled): void {
            $handled = true;
        });
        $this->configure($bot);
        self::assertFalse($this->application()->resolved(SafeExceptionHandler::class));
        DB::connection('update_log')->getSchemaBuilder()->drop('custom_max_update_logs');

        self::assertTrue($bot->handleUpdate(Update::newFromData(self::messageCreated('hi'))));
        self::assertTrue($called);
        self::assertTrue($handled);
        self::assertSame(1, $resolved);
    }

    public function testEmptyTypesPreserveExistingOrMissingFilter(): void
    {
        $this->config()->set('max-bot.modules.update_log.types', []);
        $bot = $this->bot();
        $filter = $bot->getUpdateFilter();
        $this->configure($bot);
        self::assertSame($filter, $bot->getUpdateFilter());

        $bot->setUpdateFilter(null);
        $this->configure($bot);
        self::assertNull($bot->getUpdateFilter());
    }

    public function testLogRecordsReceivingBotIdForEachBot(): void
    {
        $this->config()->set('max-bot.global_handlers', [UpdateLogConfigurator::class]);
        $this->setBots([
            self::MAIN => ['token' => 'main'],
            7000000000 => ['token' => 'other'],
        ]);
        Max::fake();
        $data = [
            'update_type' => 'future_update',
            'timestamp' => 1795900000123,
            'bot_id' => 999,
        ];
        foreach ([self::MAIN, 7000000000] as $id) {
            $this->manager()->bot($id)->handleUpdate(Update::newFromData($data));
        }

        $records = UpdateLog::query()->orderBy('id')->get();
        self::assertSame([self::MAIN, 7000000000], $records->pluck('bot_id')->all());
        foreach ($records as $record) {
            self::assertSame($data, $record->data);
        }
    }

    public function testLoggingIsDisabledWithoutConfigurator(): void
    {
        $this->bot()->handleUpdate(Update::newFromData(self::messageCreated('hi')));

        self::assertSame(0, UpdateLog::query()->count());
    }

    public function testMissingFilterAllowsUpdateAfterLogging(): void
    {
        $bot = $this->bot();
        $bot->setUpdateFilter(null);
        $this->configure($bot);
        $update = Update::newFromData(self::messageCreated('hi'));
        $filter = $bot->getUpdateFilter();
        self::assertNotNull($filter);

        self::assertTrue($filter($update));
        self::assertSame(1, UpdateLog::query()->count());
    }

    public function testMissingTypesLogsAllUpdates(): void
    {
        $this->config()->set('max-bot.modules', []);
        $bot = $this->bot();
        $this->configure($bot);
        $bot->handleUpdate(Update::newFromData(self::messageCreated('hi')));

        self::assertSame(1, UpdateLog::query()->count());
    }

    public function testPreviousFilterCanRejectAnAlreadyLoggedUpdate(): void
    {
        $bot = $this->bot();
        $called = false;
        $bot->setUpdateFilter(static function (Update $update) use (&$called): bool {
            $called = true;
            self::assertSame($update->getRawData(), UpdateLog::query()->sole()->data);

            return false;
        });
        $this->configure($bot);

        self::assertFalse($bot->handleUpdate(Update::newFromData(self::messageCreated('hi'))));
        self::assertTrue($called);
    }

    public function testPreviousFilterCanReplaceUpdateWhileLogPreservesOriginalData(): void
    {
        $bot = $this->bot();
        $original = Update::newFromData(self::messageCreated('original'));
        $replacement = Update::newFromData(self::messageCreated('replacement'));
        $bot->setUpdateFilter(static fn(): Update => $replacement);
        $this->configure($bot);
        $handled = false;
        $bot->onMessageCreated(static function (MessageCreatedEvent $event) use ($replacement, &$handled): void {
            $handled = true;
            self::assertSame($replacement, $event->update);
        });

        self::assertTrue($bot->handleUpdate($original));
        self::assertTrue($handled);
        self::assertSame($original->getRawData(), UpdateLog::query()->sole()->data);
    }

    #[DataProvider('retentionPeriods')]
    public function testPruningDeletesOnlyRecordsOlderThanRetentionPeriod(?int $days, int $expectedDays): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
        $this->config()->set('max-bot.modules.update_log.days', $days);
        $cutoff = Carbon::now()->subDays($expectedDays);
        $ids = [];
        foreach ([
            'old' => $cutoff->copy()->subDay(),
            'expired' => $cutoff->copy()->subSecond(),
            'boundary' => $cutoff,
            'fresh' => $cutoff->copy()->addSecond(),
        ] as $name => $createdAt) {
            $entry = new UpdateLog([
                'bot_id' => self::MAIN,
                'update_type' => 'future_update',
                'timestamp' => 0,
                'data' => ['update_type' => 'future_update', 'timestamp' => 0],
            ]);
            $entry->setCreatedAt($createdAt);
            $entry->save();
            $ids[$name] = $entry->id;
        }

        $this->command('model:prune', ['--model' => [UpdateLog::class], '--chunk' => 1])->assertSuccessful();

        self::assertSame(
            [$ids['boundary'], $ids['fresh']],
            UpdateLog::query()->orderBy('id')->pluck('id')->all(),
        );
    }

    #[DataProvider('invalidRetentionDays')]
    public function testRetentionDaysRejectInvalidValues(mixed $days): void
    {
        $this->config()->set('max-bot.modules.update_log.days', $days);
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.modules.update_log.days');

        (new UpdateLog())->prunable();
    }

    public function testTypesRejectNonArrayValue(): void
    {
        $this->config()->set('max-bot.modules.update_log.types', 'message_created');
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.modules.update_log.types must be an array or null.');

        $this->configure($this->bot());
    }

    public function testTypesRejectNonStringElement(): void
    {
        $this->config()->set('max-bot.modules.update_log.types', [false]);
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Element "0" of max-bot.modules.update_log.types must be a string.');

        $this->configure($this->bot());
    }

    /**
     * @param list<string>|null $types
     * @param list<string> $expected
     */
    #[DataProvider('loggingTypes')]
    public function testTypesSelectLogEntriesWithoutAffectingHandlers(?array $types, array $expected): void
    {
        $this->config()->set('max-bot.modules.update_log.types', $types);
        $this->config()->set('max-bot.handlers', [UpdateLogConfigurator::class, EchoHandler::class]);
        $fake = Max::fake();
        $bot = $this->manager()->bot(self::MAIN);

        self::assertTrue($bot->handleUpdate(Update::newFromData(self::messageCreated('hi'))));
        self::assertFalse($bot->handleUpdate(Update::newFromData([
            'update_type' => 'future_update',
            'timestamp' => 1795900000123,
        ])));

        $fake->assertMessageSent('echo: hi');
        self::assertSame($expected, UpdateLog::query()->orderBy('id')->pluck('update_type')->all());
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        /** @var Repository $config */
        $config = $app->make('config');
        $config->set('database.default', 'testing');
        $config->set('database.connections.update_log', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $config->set('max-bot.database.connection', 'update_log');
        $config->set('max-bot.database.table_prefix', 'custom_');
    }

    private function bot(): MaxBot
    {
        Max::fake();

        return $this->manager()->bot(self::MAIN);
    }

    private function configure(MaxBot $bot): void
    {
        $this->application()->make(UpdateLogConfigurator::class, [
            'botId' => self::MAIN,
        ])->configure($bot);
    }
}
