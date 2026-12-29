<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Models\Bot;
use MaxMessenger\Laravel\Models\UpdateLog;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function is_a;
use function method_exists;

final class DatabaseConfigTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int|bool|array<never, never>}>
     */
    public static function invalidValues(): iterable
    {
        foreach (self::targets() as $name => [$target]) {
            foreach (['integer' => 123, 'boolean' => false, 'array' => []] as $type => $value) {
                yield $name . ' ' . $type => [$target, $value];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function targets(): iterable
    {
        yield 'bot model' => [Bot::class];
        yield 'update log model' => [UpdateLog::class];
        yield 'bot migration' => ['2026_11_29_000000_create_max_bots_table.php'];
        yield 'update log migration' => ['2026_11_29_000001_create_max_update_logs_table.php'];
    }

    #[DataProvider('targets')]
    public function testConnectionPreservesConfiguredValuesAndUsesDefaultOnlyForNull(string $target): void
    {
        $subject = $this->makeTarget($target);
        $method = $subject instanceof Model ? 'getConnectionName' : 'getConnection';
        if ($subject instanceof Model) {
            $subject->setConnection('model_connection');
        }

        $this->config()->set('max-bot.database.connection', null);
        self::assertSame($subject instanceof Model ? 'model_connection' : null, $subject->$method());

        foreach (['', 'custom_connection'] as $connection) {
            $this->config()->set('max-bot.database.connection', $connection);
            self::assertSame($connection, $subject->$method());
        }
    }

    #[DataProvider('invalidValues')]
    public function testConnectionRejectsWrongTypes(string $target, mixed $value): void
    {
        $subject = $this->makeTarget($target);
        $this->config()->set('max-bot.database.connection', $value);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.database.connection must be a string or null.');

        if ($subject instanceof Model) {
            $subject->getConnectionName();
        } else {
            $subject->getConnection();
        }
    }

    #[DataProvider('invalidValues')]
    public function testTablePrefixRejectsWrongTypes(string $target, mixed $value): void
    {
        $subject = $this->makeTarget($target);
        $this->config()->set('max-bot.database.table_prefix', $value);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.database.table_prefix must be a string or null.');

        if ($subject instanceof Model) {
            $subject->getTable();
        } else {
            if (!method_exists($subject, 'up')) {
                self::fail('Migration must define up().');
            }

            $subject->up();
        }
    }

    public function testUnconfiguredConnectionUsesTheConnectionDeclaredByModelSubclasses(): void
    {
        $bot = new class extends Bot {
            protected $connection = 'bot_connection';
        };
        $updateLog = new class extends UpdateLog {
            protected $connection = 'update_log_connection';
        };
        $this->config()->set('max-bot.database.connection', null);

        self::assertSame('bot_connection', $bot->getConnectionName());
        self::assertSame('update_log_connection', $updateLog->getConnectionName());
    }

    private function makeTarget(string $target): Model|Migration
    {
        if (is_a($target, Model::class, true)) {
            return new $target();
        }

        $migration = match ($target) {
            '2026_11_29_000000_create_max_bots_table.php'
            => require __DIR__ . '/../../database/migrations/2026_11_29_000000_create_max_bots_table.php',
            '2026_11_29_000001_create_max_update_logs_table.php'
            => require __DIR__ . '/../../database/migrations/2026_11_29_000001_create_max_update_logs_table.php',
        };
        self::assertInstanceOf(Migration::class, $migration);

        return $migration;
    }
}
