<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Concerns;

use MaxMessenger\Bot\Model\Response\BotCommand;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;

use function is_string;
use function sprintf;
use function trim;

trait NormalizesCommands
{
    /**
     * Собирает описания команд из ответа API по их именам для сравнения с конфигурацией.
     *
     * @param list<BotCommand> $commands
     * @return array<int|non-empty-string, non-empty-string|null> Описания с именами команд в качестве ключей.
     */
    private static function mapServerCommands(array $commands): array
    {
        $descriptions = [];
        foreach ($commands as $command) {
            $descriptions[$command->getName()] = $command->getDescription();
        }

        return self::normalizeCommands($descriptions);
    }

    /**
     * Приводит команды к единому виду для сравнения и синхронизации.
     *
     * Обрезает пробельные символы по краям имён и описаний и заменяет пустые описания на `null`.
     *
     * @param array $commands Команды в формате «имя => описание».
     * @return array<int|non-empty-string, non-empty-string|null>
     */
    private static function normalizeCommands(array $commands): array
    {
        $normalized = [];
        foreach ($commands as $name => $description) {
            $name = trim((string) $name);
            if ($name === '') {
                throw new ConfigurationException('Имя команды не может быть пустым.');
            }

            if ($description !== null && !is_string($description)) {
                throw new ConfigurationException(sprintf('Описание команды "%s" должно быть строкой или null.', $name));
            }
            $description = $description !== null ? trim($description) : null;
            $normalized[$name] = $description !== '' ? $description : null;
        }

        return $normalized;
    }
}
