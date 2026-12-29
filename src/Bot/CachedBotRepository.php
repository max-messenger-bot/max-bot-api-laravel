<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Bot;

use SensitiveParameterValue;

use function array_key_exists;
use function array_values;

/**
 * Базовый класс репозитория ботов с кешированием списка, результатов поиска и токенов в памяти.
 */
abstract class CachedBotRepository implements BotRepositoryInterface
{
    /**
     * @var array<int, BotDefinition>|null
     */
    private ?array $definitions = null;
    /**
     * @var array<int, BotDefinition>
     */
    private array $resolved = [];
    /**
     * @var array<int, SensitiveParameterValue<non-empty-string>|null>
     */
    private array $tokens = [];

    public function all(): array
    {
        if ($this->definitions !== null) {
            return array_values($this->definitions);
        }

        $definitions = $this->loadAll();

        $this->definitions = $definitions;
        $this->resolved = [];
        $this->tokens = [];

        return array_values($definitions);
    }

    public function find(int $id): ?BotDefinition
    {
        if ($this->definitions !== null) {
            return $this->definitions[$id] ?? null;
        }
        if (isset($this->resolved[$id])) {
            return $this->resolved[$id];
        }
        $definition = $this->loadById($id);
        if ($definition !== null) {
            $this->resolved[$id] = $definition;
        }

        return $definition;
    }

    public function getToken(int $id): ?string
    {
        if (array_key_exists($id, $this->tokens)) {
            return $this->tokens[$id]?->getValue();
        }

        if ($this->definitions !== null || isset($this->resolved[$id])) {
            $definition = $this->definitions !== null
                ? $this->definitions[$id] ?? null
                : $this->resolved[$id];

            return $definition !== null && $definition->hasToken() ? $definition->getToken() : null;
        }

        $token = $this->loadToken($id);
        $this->tokens[$id] = $token !== null ? new SensitiveParameterValue($token) : null;

        return $token;
    }

    /**
     * Загружает полный список ботов из источника.
     *
     * @return array<int, BotDefinition>
     */
    abstract protected function loadAll(): array;

    /**
     * Загружает бота из источника по его идентификатору в МАКС.
     */
    abstract protected function loadById(int $id): ?BotDefinition;

    /**
     * Загружает токен бота из источника по его идентификатору в МАКС.
     *
     * @return non-empty-string|null
     */
    abstract protected function loadToken(int $id): ?string;
}
