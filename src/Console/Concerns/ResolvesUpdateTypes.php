<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Concerns;

use MaxMessenger\Bot\Model\Enum\UpdateType;
use MaxMessenger\Laravel\Bot\BotDefinition;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Support\PackageConfig;

use function array_values;
use function is_string;
use function sprintf;

trait ResolvesUpdateTypes
{
    /**
     * Готовит фильтр событий для Webhook или Long Polling. Использует настройки бота или общую конфигурацию,
     * проверяет типы событий и убирает дубликаты.
     *
     * @return list<UpdateType>|null Типы событий или `null` для получения всех событий.
     */
    private function resolveUpdateTypes(BotDefinition $definition, PackageConfig $config): ?array
    {
        $types = $definition->types ?? $config->array('types');
        if ($types === null || $types === []) {
            return null;
        }
        $resolved = [];
        /** @var mixed $type */
        foreach ($types as $type) {
            $updateType = match (true) {
                $type instanceof UpdateType => $type,
                is_string($type) => UpdateType::tryFrom($type),
                default => null,
            };
            if ($updateType === null) {
                throw new ConfigurationException(sprintf('Bot %d: Unknown update type.', $definition->id));
            }
            $resolved[$updateType->value] = $updateType;
        }

        return array_values($resolved);
    }
}
