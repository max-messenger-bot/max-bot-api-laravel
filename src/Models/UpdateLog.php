<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use MaxMessenger\Laravel\Support\PackageConfig;

use function app;
use function now;

/**
 * Запись журнала входящих обновлений МАКС.
 *
 * @property int $id Идентификатор записи.
 * @property int $bot_id Идентификатор бота, получившего обновление.
 * @property non-empty-string $update_type Тип обновления.
 * @property non-negative-int $timestamp Unix-время события в миллисекундах.
 * @property array $data Полные сырые данные обновления.
 * @property Carbon|null $created_at Дата добавления записи.
 */
class UpdateLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'id' => 'integer',
        'bot_id' => 'integer',
        'timestamp' => 'integer',
        'data' => 'array',
    ];
    protected $fillable = ['bot_id', 'update_type', 'timestamp', 'data'];

    public function getConnectionName(): ?string
    {
        return app(PackageConfig::class)->string('database.connection') ?? parent::getConnectionName();
    }

    public function getTable(): string
    {
        return (app(PackageConfig::class)->string('database.table_prefix') ?? '') . 'max_update_logs';
    }

    /**
     * Возвращает записи, срок хранения которых истёк по дате добавления в БД.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $days = app(PackageConfig::class)->positiveInt('modules.update_log.days') ?? 30;

        return static::query()->where('created_at', '<', now()->subDays($days));
    }
}
