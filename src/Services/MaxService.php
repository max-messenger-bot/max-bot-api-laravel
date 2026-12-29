<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Services;

use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;

/**
 * Предоставляет API бота с выбором бота по умолчанию на время текущего запроса.
 *
 * @mixin MaxApiClient
 */
final class MaxService
{
    private ?int $defaultBotId = null;

    public function __construct(
        private readonly BotManagerService $manager,
    ) {}

    public function __call(string $method, array $arguments): mixed
    {
        return $this->viaBot()->$method(...$arguments);
    }

    /**
     * Подменяет API всех ботов для тестов.
     *
     * @param array<string, FakeResponse> $responses Ответы по шаблонам запросов.
     */
    public function fake(array $responses = []): MaxFake
    {
        return $this->manager->fake($responses);
    }

    /**
     * Меняет бота по умолчанию для текущего запроса.
     *
     * @param int|null $id Идентификатор бота в МАКС или `null` для возврата к настройкам пакета.
     */
    public function setDefaultBot(?int $id): void
    {
        $this->defaultBotId = $id;
    }

    /**
     * Возвращает API-клиент указанного бота или бота по умолчанию для текущего запроса.
     *
     * @param int|null $id Идентификатор бота в МАКС или `null` для бота по умолчанию.
     * @throws BotNotFoundException Если токен бота не найден или бот по умолчанию нельзя определить.
     */
    public function viaBot(?int $id = null): MaxApiClient
    {
        return $this->manager->api($id ?? $this->defaultBotId);
    }
}
