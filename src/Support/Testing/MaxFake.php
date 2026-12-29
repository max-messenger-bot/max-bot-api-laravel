<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Support\Testing;

use Closure;
use Illuminate\Support\Str;
use JsonException;
use MaxMessenger\Bot\Contract\Http\HttpClientInterface;
use MaxMessenger\Bot\Contract\Http\HttpRequestInterface;
use MaxMessenger\Bot\Contract\Http\HttpResponseInterface;
use MaxMessenger\Bot\HttpClient\HttpResponse;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Laravel\Contracts\ApiClientConfiguratorInterface;
use PHPUnit\Framework\Assert;

use function array_filter;
use function array_values;
use function count;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_str;
use function parse_url;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function substr;
use function time;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;
use const PHP_URL_PATH;
use const PHP_URL_QUERY;

/**
 * Подмена API МАКС для тестов: записывает запросы ботов и отвечает заготовленными данными.
 *
 * Включается через `Max::fake()`. Ответы задаются массивом «шаблон => ответ», где шаблон — путь (`/messages`)
 * или метод и путь (`POST /messages`), в том числе с `*`. Ответ задаётся объектом {@see FakeResponse}.
 */
final class MaxFake implements ApiClientConfiguratorInterface
{
    /**
     * @var list<RecordedRequest>
     */
    private array $recorded = [];
    /**
     * @var array<string, FakeResponse>
     */
    private array $responses;
    private int $sequence = 0;

    /**
     * @param array<string, FakeResponse> $responses
     */
    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    /**
     * @param (Closure(RecordedRequest): bool)|string|null $callbackOrText Условие или текст сообщения;
     *     `null` — любое сообщение.
     */
    public function assertMessageNotSent(Closure|string|null $callbackOrText = null): void
    {
        Assert::assertCount(0, $this->messages($callbackOrText), 'An unexpected message was sent.');
    }

    /**
     * @param (Closure(RecordedRequest): bool)|string|null $callbackOrText Условие или ожидаемый текст сообщения;
     *     `null` — любое сообщение.
     */
    public function assertMessageSent(Closure|string|null $callbackOrText = null): void
    {
        Assert::assertNotEmpty($this->messages($callbackOrText), 'The expected message was not sent.');
    }

    /**
     * @param (Closure(RecordedRequest): bool)|string $callbackOrPattern Условие или шаблон запроса.
     */
    public function assertNotSent(Closure|string $callbackOrPattern): void
    {
        Assert::assertCount(0, $this->recorded($callbackOrPattern), 'An unexpected request was sent.');
    }

    public function assertNothingSent(): void
    {
        Assert::assertCount(0, $this->recorded, sprintf('%d unexpected requests were sent.', count($this->recorded)));
    }

    /**
     * @param (Closure(RecordedRequest): bool)|string $callbackOrPattern Условие или шаблон запроса,
     *     например `POST /messages`.
     */
    public function assertSent(Closure|string $callbackOrPattern): void
    {
        Assert::assertNotEmpty($this->recorded($callbackOrPattern), 'The expected request was not sent.');
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->recorded, 'Unexpected number of requests.');
    }

    /**
     * @param string|null $url Ожидаемый адрес Webhook или `null` для любого.
     * @param int|null $botId Идентификатор бота в МАКС или `null` для любого.
     */
    public function assertWebhookSet(?string $url = null, ?int $botId = null): void
    {
        $found = $this->recorded(static fn(RecordedRequest $request): bool
            => $request->method === 'POST'
            && $request->path === '/subscriptions'
            && ($url === null || ($request->body['url'] ?? null) === $url)
            && ($botId === null || $request->botId === $botId));

        Assert::assertNotEmpty($found, 'The expected webhook subscription was not created.');
    }

    public function configureClient(MaxApiClient $client, int $id): void {}

    public function configureConfig(MaxApiConfig $config, int $id): void
    {
        $client = new class ($this, $id, $config->getBaseUrl()) implements HttpClientInterface {
            public function __construct(
                private readonly MaxFake $fake,
                private readonly int $botId,
                private readonly string $baseUrl,
            ) {}

            public function request(HttpRequestInterface $request): HttpResponseInterface
            {
                return $this->fake->handle($this->botId, $request, $this->baseUrl);
            }
        };
        $config->setHttpClient($client);
        $config->setHttpClientForUpdates($client);
        $config->setHttpClientForUploader($client);
    }

    /**
     * Создаёт ответ API с произвольным кодом, например для проверки обработки ошибок.
     */
    public static function createJsonResponse(array $data, int $status = 200): HttpResponseInterface
    {
        return new HttpResponse(
            $status,
            'application/json; charset=utf-8',
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Записывает запрос и возвращает ответ для подмены API.
     *
     * @internal Вызывается HTTP-клиентом, созданным в configureConfig().
     */
    public function handle(int $botId, HttpRequestInterface $request, ?string $baseUrl = null): HttpResponseInterface
    {
        $url = $request->getUrl();
        if ($baseUrl !== null && str_starts_with($url, $baseUrl . '/')) {
            $url = substr($url, strlen($baseUrl));
        }
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string|array> $query */
        $recorded = new RecordedRequest(
            botId: $botId,
            method: strtoupper($request->getMethod()),
            path: (string) parse_url($url, PHP_URL_PATH),
            query: $query,
            body: self::decodeBody($request),
        );
        $this->recorded[] = $recorded;

        $response = $this->findResponse($recorded) ?? FakeResponse::fromArray($this->defaultResponse($recorded));

        return $response->resolve($recorded);
    }

    /**
     * @param (Closure(RecordedRequest): bool)|string|null $callbackOrText Условие или текст сообщения.
     * @return list<RecordedRequest>
     */
    public function messages(Closure|string|null $callbackOrText = null): array
    {
        $callback = is_string($callbackOrText)
            ? static fn(RecordedRequest $request): bool => $request->getText() === $callbackOrText
            : $callbackOrText;

        return $this->recorded(
            static fn(RecordedRequest $request): bool
                => $request->method === 'POST'
                && $request->path === '/messages'
                && ($callback === null || $callback($request)),
        );
    }

    /**
     * @param (Closure(RecordedRequest): bool)|string|null $callbackOrPattern Условие или шаблон запроса.
     * @return list<RecordedRequest>
     */
    public function recorded(Closure|string|null $callbackOrPattern = null): array
    {
        if ($callbackOrPattern === null) {
            return $this->recorded;
        }

        $callback = is_string($callbackOrPattern)
            ? static fn(RecordedRequest $request): bool => self::matches($callbackOrPattern, $request)
            : $callbackOrPattern;

        return array_values(array_filter($this->recorded, $callback));
    }

    /**
     * Задаёт ответ для запросов, подходящих под шаблон.
     *
     * @param string $pattern Путь или метод и путь, например `GET /me`.
     * @return $this
     */
    public function respond(string $pattern, FakeResponse $response): self
    {
        $this->responses[$pattern] = $response;

        return $this;
    }

    private static function decodeBody(HttpRequestInterface $request): ?array
    {
        $body = $request->getBody();
        if ($body === null || !str_contains($body->getContentType(), 'json')) {
            return null;
        }

        $content = $body->getBody();
        $content = is_string($content) ? $content : $content->getContents();

        try {
            /** @var mixed $data */
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultResponse(RecordedRequest $request): array
    {
        return match ($request->method . ' ' . $request->path) {
            'GET /me' => [
                'user_id' => 1,
                'first_name' => 'Fake bot',
                'username' => 'fake_bot',
                'is_bot' => true,
                'last_activity_time' => time() * 1000,
            ],
            'GET /updates' => ['updates' => [], 'marker' => null],
            'GET /subscriptions' => ['subscriptions' => []],
            'POST /messages' => ['message' => $this->fakeMessage($request)],
            default => ['success' => true],
        };
    }

    /**
     * @return array{
     *     recipient: array{chat_id: int|null, chat_type: 'chat'|'dialog', user_id: int|null},
     *     timestamp: int|float,
     *     body: array{mid: non-empty-string, seq: int, text: string|null}
     * }
     */
    private function fakeMessage(RecordedRequest $request): array
    {
        $this->sequence++;
        /** @var mixed $chatId */
        $chatId = $request->query['chat_id'] ?? null;
        /** @var mixed $userId */
        $userId = $request->query['user_id'] ?? null;
        $numericChatId = is_numeric($chatId) ? (int) $chatId : null;
        $numericUserId = is_numeric($userId) ? (int) $userId : null;

        return [
            'recipient' => [
                'chat_id' => $chatId === null ? $numericUserId : $numericChatId,
                'chat_type' => $numericChatId === null ? 'dialog' : 'chat',
                'user_id' => $numericUserId,
            ],
            'timestamp' => time() * 1000,
            'body' => [
                'mid' => 'fake.' . $this->sequence,
                'seq' => $this->sequence,
                'text' => $request->getText(),
            ],
        ];
    }

    private function findResponse(RecordedRequest $request): ?FakeResponse
    {
        foreach ($this->responses as $pattern => $response) {
            if (self::matches($pattern, $request)) {
                return $response;
            }
        }

        return null;
    }

    private static function matches(string $pattern, RecordedRequest $request): bool
    {
        return str_contains($pattern, ' ')
            ? Str::is(strtoupper($pattern), $request->method . ' ' . strtoupper($request->path))
            : Str::is($pattern, $request->path);
    }
}
