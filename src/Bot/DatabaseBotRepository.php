<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Bot;

use MaxMessenger\Laravel\Models\Bot;

/**
 * Боты из базы данных. Первичный ключ записи — идентификатор бота в МАКС.
 */
final class DatabaseBotRepository extends CachedBotRepository
{
    /**
     * @return array<int, BotDefinition>
     */
    protected function loadAll(): array
    {
        $definitions = [];
        foreach (Bot::query()->orderBy('id')->get() as $bot) {
            $definitions[$bot->id] = $bot->toBotDefinition();
        }

        return $definitions;
    }

    protected function loadById(int $id): ?BotDefinition
    {
        return Bot::query()->find($id)?->toBotDefinition();
    }

    protected function loadToken(int $id): ?string
    {
        $model = Bot::query()->find($id, ['token']);
        /** @var string|null $token */
        $token = $model?->getAttribute('token');

        return $token !== '' ? $token : null;
    }
}
