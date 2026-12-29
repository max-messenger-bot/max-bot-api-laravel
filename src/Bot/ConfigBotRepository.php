<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Bot;

use MaxMessenger\Bot\Model\Enum\UpdateType;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Support\PackageConfig;

use function array_values;
use function is_array;
use function is_int;
use function sprintf;

/**
 * Боты из секции `bots` конфигурации `max-bot`.
 *
 * В список попадают записи с заданным идентификатором бота в МАКС (`id`).
 */
final class ConfigBotRepository implements BotRepositoryInterface
{
    /**
     * @var array<int, BotDefinition>|null
     */
    private ?array $definitions = null;

    public function __construct(
        private readonly PackageConfig $config,
    ) {}

    public function all(): array
    {
        return array_values($this->getDefinitions());
    }

    public function find(int $id): ?BotDefinition
    {
        return $this->getDefinitions()[$id] ?? null;
    }

    public function getToken(int $id): ?string
    {
        $definition = $this->find($id);

        return $definition !== null && $definition->hasToken() ? $definition->getToken() : null;
    }

    /**
     * @return array<int, BotDefinition>
     */
    private function getDefinitions(): array
    {
        if ($this->definitions !== null) {
            return $this->definitions;
        }

        $definitions = [];
        /** @var mixed $entry */
        foreach ($this->config->array('bots') ?? [] as $key => $entry) {
            if (is_array($entry) && !isset($entry['id'])) {
                continue;
            }

            $definition = self::makeDefinition($key, $entry);

            if (isset($definitions[$definition->id])) {
                throw new ConfigurationException(
                    sprintf('max-bot.bots.%s.id contains a duplicate bot ID (%d).', $key, $definition->id),
                );
            }

            $definitions[$definition->id] = $definition;
        }

        return $this->definitions = $definitions;
    }

    private static function makeDefinition(int|string $key, mixed $entry): BotDefinition
    {
        if (!is_array($entry)) {
            throw new ConfigurationException(sprintf('max-bot.bots.%s must be an array.', $key));
        }

        $id = $entry['id'] ?? null;
        if (!is_int($id)) {
            throw new ConfigurationException(
                sprintf('max-bot.bots.%s.id must be the bot ID in MAX (an integer).', $key),
            );
        }

        /**
         * @var array{
         *     token?: string|null,
         *     secret?: string|null,
         *     name?: string|null,
         *     handlers?: string[]|null,
         *     commands?: string[]|null,
         *     types?: array<UpdateType|string>|null,
         *     params?: mixed,
         * } $entry
         */
        return new BotDefinition(
            $id,
            $entry['token'] ?? null,
            $entry['secret'] ?? null,
            $entry['name'] ?? null,
            $entry['handlers'] ?? null,
            $entry['commands'] ?? null,
            $entry['types'] ?? null,
            $entry['params'] ?? null,
        );
    }
}
