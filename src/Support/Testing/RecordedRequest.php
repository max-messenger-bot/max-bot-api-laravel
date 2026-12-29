<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Support\Testing;

/**
 * Запрос к API, записанный {@see MaxFake}.
 */
final readonly class RecordedRequest
{
    /**
     * @param int $botId Идентификатор бота в МАКС, от имени которого выполнен запрос.
     * @param non-empty-string $method Метод запроса в верхнем регистре.
     * @param string $path Путь запроса без адреса API и строки параметров, например `/messages`.
     * @param array<string|array> $query Параметры строки запроса, включая вложенные параметры.
     * @param array|null $body Тело запроса, разобранное из JSON, или `null`.
     */
    public function __construct(
        public int $botId,
        public string $method,
        public string $path,
        public array $query,
        public ?array $body,
    ) {}

    public function getText(): ?string
    {
        /** @psalm-suppress MixedReturnStatement */
        return $this->body['text'] ?? null;
    }
}
