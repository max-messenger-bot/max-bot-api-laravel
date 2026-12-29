<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MaxMessenger\Laravel\Tests\Support\TestCase;

use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

final class UpdateMigrationTest extends TestCase
{
    public function testMigrationStoresRawUpdateAndInsertionTimeOnConfiguredConnection(): void
    {
        $this->config()->set('database.connections.update_log', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->config()->set('max-bot.database.connection', 'update_log');
        $this->config()->set('max-bot.database.table_prefix', 'custom_');
        $connection = DB::connection('update_log');
        $schema = $connection->getSchemaBuilder();
        $table = 'custom_max_update_logs';
        $migration = require __DIR__ . '/../../database/migrations/2026_11_29_000001_create_max_update_logs_table.php';
        self::assertInstanceOf(Migration::class, $migration);
        $migration->up();

        try {
            $data = [
                'update_type' => 'future_update',
                'timestamp' => 1795900000123,
                'message' => ['body' => ['mid' => 'mid.1', 'text' => 'Текст', 'attachments' => []]],
                'extra' => ['user_id' => 6000000000, 'enabled' => false, 'value' => null],
            ];
            $connection->table($table)->insert([
                'bot_id' => 7000000000,
                'update_type' => $data['update_type'],
                'timestamp' => $data['timestamp'],
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
            ]);
            $stored = $connection->table($table)->first();
            self::assertNotNull($stored);
            self::assertSame(7000000000, $stored->bot_id);
            self::assertSame($data['update_type'], $stored->update_type);
            self::assertSame($data['timestamp'], $stored->timestamp);
            self::assertIsString($stored->data);
            self::assertSame($data, json_decode($stored->data, true, flags: JSON_THROW_ON_ERROR));
            self::assertNotNull($stored->created_at);
            self::assertNotNull($stored->id);
        } finally {
            $migration->down();
        }

        self::assertFalse($schema->hasTable($table));
    }
}
