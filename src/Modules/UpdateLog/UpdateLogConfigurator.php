<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Modules\UpdateLog;

use MaxMessenger\Bot\Contract\BotConfiguratorInterface;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Models\UpdateLog;
use MaxMessenger\Laravel\Support\PackageConfig;
use Throwable;

use function in_array;

/**
 * Подключает сохранение входящих обновлений в журнал базы данных с отбором по типу.
 */
final readonly class UpdateLogConfigurator implements BotConfiguratorInterface
{
    public function __construct(
        private PackageConfig $config,
        private int $botId,
    ) {}

    /**
     * Оборачивает фильтр бота, сохраняя исходное обновление до проверки и преобразования.
     *
     * @param MaxBot $bot Настраиваемый бот.
     */
    public function configure(MaxBot $bot): void
    {
        $types = $this->config->strings('modules.update_log.types');
        if ($types !== []) {
            $filter = $bot->getUpdateFilter();
            $bot->setUpdateFilter(function (Update $update) use ($filter, $types): bool|Update {
                $this->saveUpdate($update, $types);

                return $filter !== null ? $filter($update) : true;
            });
        }
    }

    /**
     * @param string[]|null $types
     */
    private function saveUpdate(Update $update, ?array $types): void
    {
        try {
            if ($types === null || in_array($update->getUpdateTypeRaw(), $types, true)) {
                UpdateLog::query()->create([
                    'bot_id' => $this->botId,
                    'update_type' => $update->getUpdateTypeRaw(),
                    'timestamp' => $update->getTimestampRaw(),
                    'data' => $update->getRawData(),
                ]);
            }
        } catch (Throwable $exception) {
            $this->config->getSafeExceptionHandler()->report($exception);
        }
    }
}
