<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Bot;

/**
 * Источник списка ботов.
 */
interface BotRepositoryInterface
{
    /**
     * @return list<BotDefinition>
     */
    public function all(): array;

    public function find(int $id): ?BotDefinition;

    /**
     * @return non-empty-string|null
     */
    public function getToken(int $id): ?string;
}
