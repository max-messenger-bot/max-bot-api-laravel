<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\HttpClient\HttpResponse;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FakeResponseTest extends TestCase
{
    public function testArrayResponsePreservesStatusAndUnicode(): void
    {
        $response = FakeResponse::fromArray(['message' => 'Ошибка'], 403)->resolve($this->request());

        self::assertSame(403, $response->getHttpCode());
        self::assertSame('application/json; charset=utf-8', $response->getContentType());
        self::assertSame('{"message":"Ошибка"}', $response->getBody());
    }

    public function testCallbackCanReturnAnHttpResponse(): void
    {
        $response = new HttpResponse(503, body: 'unavailable');
        $fake = FakeResponse::fromCallback(static fn(RecordedRequest $_request) => $response);

        self::assertSame($response, $fake->resolve($this->request()));
    }

    public function testCallbackReceivesEachRequest(): void
    {
        $fake = FakeResponse::fromCallback(static fn(RecordedRequest $request): array => ['bot' => $request->botId]);

        self::assertSame('{"bot":100}', $fake->resolve($this->request(100))->getBody());
        self::assertSame('{"bot":101}', $fake->resolve($this->request(101))->getBody());
    }

    public function testCallbackThrowIsPropagated(): void
    {
        $fake = FakeResponse::fromCallback(static fn(RecordedRequest $_request): never
            => throw new RuntimeException('Network error'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Network error');

        $fake->resolve($this->request());
    }

    public function testHttpResponseIsReturnedUnchanged(): void
    {
        $response = new HttpResponse(201, body: 'created');

        self::assertSame($response, FakeResponse::fromResponse($response)->resolve($this->request()));
    }

    private function request(int $botId = 100): RecordedRequest
    {
        return new RecordedRequest($botId, 'GET', '/me', [], null);
    }
}
