<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Support\Testing;

use Closure;
use MaxMessenger\Bot\Contract\Http\HttpResponseInterface;
use MaxMessenger\Bot\HttpClient\HttpResponse;

use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

/**
 * Заготовленный ответ API или callback, формирующий ответ по запросу.
 */
final readonly class FakeResponse
{
    /**
     * @var Closure(RecordedRequest): (array|HttpResponseInterface)
     */
    private Closure $callback;

    /**
     * @param Closure(RecordedRequest): (array|HttpResponseInterface) $callback
     */
    private function __construct(
        Closure $callback,
        private int $status = 200,
    ) {
        $this->callback = $callback;
    }

    /**
     * Создаёт JSON-ответ из массива данных.
     */
    public static function fromArray(array $data, int $status = 200): self
    {
        return new self(static fn(RecordedRequest $_request): array => $data, $status);
    }

    /**
     * Создаёт ответ, вычисляемый для каждого подходящего запроса.
     *
     * @param Closure(RecordedRequest): (array|HttpResponseInterface) $callback
     */
    public static function fromCallback(Closure $callback): self
    {
        return new self($callback);
    }

    /**
     * Создаёт ответ из готового HTTP-ответа.
     */
    public static function fromResponse(HttpResponseInterface $response): self
    {
        return new self(static fn(RecordedRequest $_request): HttpResponseInterface => $response);
    }

    /**
     * Вызывает callback для запроса и возвращает HTTP-ответ.
     */
    public function resolve(RecordedRequest $request): HttpResponseInterface
    {
        $response = ($this->callback)($request);

        return $response instanceof HttpResponseInterface
            ? $response
            : new HttpResponse(
                $this->status,
                'application/json; charset=utf-8',
                json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            );
    }
}
