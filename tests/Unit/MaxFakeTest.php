<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\HttpClient\HttpRequest;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class MaxFakeTest extends TestCase
{
    public function testAssertNotSentAcceptsNonMatchingPatternAndCallback(): void
    {
        $fake = new MaxFake();
        $fake->handle(101, new HttpRequest('GET', 'https://example.com/me'));

        $fake->assertNotSent('POST /me');
        $fake->assertNotSent('/messages*');
        $fake->assertNotSent(static fn(RecordedRequest $request): bool => $request->botId === 102);
        $fake->assertSentCount(1);
    }

    public function testAssertNotSentRejectsMatchingCallback(): void
    {
        $fake = new MaxFake();
        $fake->handle(101, new HttpRequest('GET', 'https://example.com/me'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('An unexpected request was sent.');

        $fake->assertNotSent(static fn(RecordedRequest $request): bool => $request->botId === 101);
    }

    public function testAssertNotSentRejectsMatchingWildcard(): void
    {
        $fake = new MaxFake();
        $fake->handle(101, new HttpRequest('GET', 'https://example.com/chats/77'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('An unexpected request was sent.');

        $fake->assertNotSent('GET /chats/*');
    }

    public function testRespondCallbackReceivesRecordedRequest(): void
    {
        $fake = new MaxFake();
        $fake->respond('GET /chats/*', FakeResponse::fromCallback(static function (RecordedRequest $request): array {
            self::assertSame(101, $request->botId);
            self::assertSame('GET', $request->method);
            self::assertSame('/chats/77', $request->path);
            self::assertSame(['count' => '2'], $request->query);
            self::assertNull($request->body);

            return ['chat_id' => 77];
        }));

        $response = $fake->handle(101, new HttpRequest('GET', 'https://example.com/chats/77?count=2'));

        self::assertSame('{"chat_id":77}', $response->getBody());
        $fake->assertSentCount(1);
    }

    public function testRespondCallbackSupportsHttpResponse(): void
    {
        $fake = new MaxFake();
        $response = MaxFake::createJsonResponse(['message' => 'denied'], 403);
        $fake->respond('/me', FakeResponse::fromCallback(static fn(RecordedRequest $_request) => $response));

        self::assertSame($response, $fake->handle(101, new HttpRequest('GET', 'https://example.com/me')));
    }

    public function testRespondPreservesExplicitHttpResponse(): void
    {
        $fake = new MaxFake();
        $response = MaxFake::createJsonResponse(['message' => 'denied'], 403);
        $fake->respond('POST /messages', FakeResponse::fromResponse($response));

        self::assertSame($response, $fake->handle(101, new HttpRequest('POST', 'https://example.com/messages')));
    }

    public function testRespondReplacesExistingResponseForSubsequentRequests(): void
    {
        $fake = new MaxFake(['/me' => FakeResponse::fromArray(['user_id' => 1])]);
        $request = new HttpRequest('GET', 'https://example.com/me');

        self::assertSame('{"user_id":1}', $fake->handle(101, $request)->getBody());
        self::assertSame($fake, $fake->respond('/me', FakeResponse::fromArray(['user_id' => 2])));
        self::assertSame('{"user_id":2}', $fake->handle(101, $request)->getBody());
        $fake->assertSentCount(2);
    }

    public function testSendMessageToUserReturnsStableIntegerChatId(): void
    {
        $fake = new MaxFake();
        $config = new MaxApiConfig('test-token');
        $fake->configureConfig($config, 101);
        $client = new MaxApiClient($config);

        foreach (['First message', 'Second message'] as $text) {
            $recipient = $client->sendMessageToUser(42, $text)->getMessage()->getRecipient();
            self::assertSame(42, $recipient->getChatId());
            self::assertSame(42, $recipient->getUserId());
            self::assertSame('dialog', $recipient->getChatTypeRaw());
        }
    }
}
