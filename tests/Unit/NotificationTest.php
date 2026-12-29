<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\Event;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Notifications\MaxMessage;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Laravel\Tests\Support\TestNotification;
use MaxMessenger\Laravel\Tests\Support\TestUser;
use RuntimeException;
use UnexpectedValueException;

final class NotificationTest extends TestCase
{
    public function testChannelReusesCachedBotAcrossScopes(): void
    {
        $fake = Max::fake();
        (new TestUser(42))->notify(new TestNotification('first'));

        $this->application()->forgetScopedInstances();
        $this->setBots([self::SECOND => ['token' => 'token-other']]);
        (new TestUser(42))->notify(new TestNotification('second'));

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::MAIN && $request->getText() === 'first');
        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::MAIN && $request->getText() === 'second');
    }

    public function testFailedSendingFiresEvent(): void
    {
        Event::fake([NotificationFailed::class]);
        Max::fake([
            'POST /messages' => FakeResponse::fromResponse(
                MaxFake::createJsonResponse(['code' => 'chat.denied', 'message' => 'denied'], 403),
            ),
        ]);

        try {
            (new TestUser(42))->notify(new TestNotification(new MaxMessage('Заказ оформлен')));
            self::fail('Exception expected.');
        } catch (RuntimeException) {
        }

        Event::assertDispatched(NotificationFailed::class);
    }

    public function testMessageOverridesBotRecipientAndLinkPreview(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake();
        $message = (new MaxMessage('text'))->bot(self::SECOND)->toUser(88)->disableLinkPreview();

        (new TestUser(['chat_id' => 5, 'bot' => self::FIRST]))->notify(new TestNotification($message));

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::SECOND
            && ($request->query['user_id'] ?? null) === '88'
            && !isset($request->query['chat_id'])
            && ($request->query['disable_link_preview'] ?? null) === 'true');
        $fake->assertSentCount(1);
    }

    public function testMessageRecipientOverridesRoute(): void
    {
        $fake = Max::fake();

        (new TestUser(42))->notify(new TestNotification(
            (new MaxMessage())->line('Первая')->line('Вторая')->toChat(77)->silent()->markdown(),
        ));

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->query['chat_id'] === '77'
            && $request->getText() === "Первая\nВторая"
            && ($request->body['notify'] ?? null) === false
            && ($request->body['format'] ?? null) === 'markdown');
    }

    public function testNothingIsSentWithoutRecipient(): void
    {
        $fake = Max::fake();

        (new TestUser(null))->notify(new TestNotification(new MaxMessage('text')));

        $fake->assertNothingSent();
    }

    public function testRouteSelectsBotAndChat(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake();

        (new TestUser(['chat_id' => 5, 'bot' => self::SECOND]))->notify(new TestNotification(new MaxMessage('text')));

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::SECOND && $request->query['chat_id'] === '5');
    }

    public function testSendsToUserFromRoute(): void
    {
        $fake = Max::fake();
        $user = new TestUser(42);
        $notification = new TestNotification('Заказ оформлен');

        self::assertSame(42, $user->routeNotificationForMax());
        self::assertSame('Заказ оформлен', $notification->toMax($user));
        $user->notify($notification);

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->query['user_id'] === '42' && $request->getText() === 'Заказ оформлен');
    }

    public function testStringBotIdInRouteIsRejected(): void
    {
        Max::fake();

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('MAX notification route "bot" must be an int or null.');
        (new TestUser(['chat_id' => 5, 'bot' => '100']))->notify(new TestNotification('text'));
    }
}
