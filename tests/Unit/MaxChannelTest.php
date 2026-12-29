<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use LogicException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Notifications\MaxChannel;
use MaxMessenger\Laravel\Notifications\MaxMessage;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Laravel\Tests\Support\TestNotification;
use MaxMessenger\Laravel\Tests\Support\TestUser;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

use function sprintf;

final class MaxChannelTest extends TestCase
{
    #[TestWith(['user_id', '42'])]
    #[TestWith(['chat_id', '500'])]
    #[TestWith(['bot', '100'])]
    #[TestWith(['user_id', false])]
    #[TestWith(['chat_id', false])]
    #[TestWith(['bot', false])]
    #[TestWith(['user_id', 42.0])]
    #[TestWith(['chat_id', 500.0])]
    #[TestWith(['bot', 100.0])]
    #[TestWith(['user_id', []])]
    #[TestWith(['chat_id', []])]
    #[TestWith(['bot', []])]
    public function testInvalidRouteFieldIsRejected(string $key, mixed $value): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(sprintf('MAX notification route "%s" must be an int or null.', $key));

        $message = (new MaxMessage('hello'))->toUser(42);

        (new MaxChannel($this->application()))->send(new TestUser([$key => $value]), new TestNotification($message));
    }

    public function testInvalidToMaxResultIsRejected(): void
    {
        $notification = new class extends Notification {
            public function toMax(object $_notifiable): int
            {
                return 123;
            }
        };

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('::toMax() must return');

        (new MaxChannel($this->application()))->send(new TestUser(42), $notification);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMessageRecipientAndBotSkipRoute(bool $toChat): void
    {
        $fake = Max::fake();
        $notifiable = new class {
            public function routeNotificationFor(string $_driver, Notification $_notification): never
            {
                throw new LogicException('Route must not be called when the message has a recipient and bot.');
            }
        };
        $message = (new MaxMessage('hello'))->bot(self::MAIN);
        if ($toChat) {
            $message->toChat(500);
        } else {
            $message->toUser(42);
        }

        (new MaxChannel($this->application()))->send($notifiable, new TestNotification($message));

        $fake->assertMessageSent(
            static fn(RecordedRequest $request): bool
                => $request->botId === self::MAIN
                && (
                    $toChat
                    ? ($request->query['chat_id'] ?? null) === '500'
                    : ($request->query['user_id'] ?? null) === '42'
                ),
        );
        $fake->assertSentCount(1);
    }

    public function testMissingToMaxMethodIsRejected(): void
    {
        $fake = Max::fake();
        $channel = new MaxChannel($this->application());

        try {
            $channel->send(new TestUser(42), new Notification());
            self::fail('Notification without toMax() was accepted.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('has no toMax() method', $exception->getMessage());
        }

        $fake->assertNothingSent();
    }

    #[TestWith(['missing'])]
    #[TestWith(['exception'])]
    #[TestWith(['result'])]
    #[TestWith(['route'])]
    public function testPreparationFailureFiresEventAndRethrows(string $failure): void
    {
        Event::fake([NotificationFailed::class]);
        $notifiable = new TestUser($failure === 'route' ? ['user_id' => '42'] : 42);
        $notification = match ($failure) {
            'missing' => new Notification(),
            'exception' => new class extends Notification {
                public function toMax(object $_notifiable): never
                {
                    throw new RuntimeException('Preparation failed.');
                }
            },
            'result' => new class extends Notification {
                public function toMax(object $_notifiable): int
                {
                    return 123;
                }
            },
            default => new TestNotification('hello'),
        };

        try {
            (new MaxChannel($this->application()))->send($notifiable, $notification);
            self::fail('Exception expected.');
        } catch (Throwable $exception) {
            $expectedExceptionClass = match ($failure) {
                'missing' => LogicException::class,
                'exception' => RuntimeException::class,
                default => UnexpectedValueException::class,
            };
            self::assertInstanceOf($expectedExceptionClass, $exception);

            Event::assertDispatched(NotificationFailed::class, static fn(NotificationFailed $event): bool
                => $event->notifiable === $notifiable
                && $event->notification === $notification
                && $event->channel === 'max'
                && ($event->data['exception'] ?? null) === $exception);
        }
    }

    /**
     * @param array<string, int|null>|int|null $route
     */
    #[TestWith([42, null, null, null, 42, null, self::MAIN])]
    #[TestWith([null, 42, null, null, 42, null, self::MAIN])]
    #[TestWith([['user_id' => null, 'chat_id' => null, 'bot' => null], 42, null, null, 42, null, self::MAIN])]
    #[TestWith([['chat_id' => 500, 'bot' => self::SECOND], 42, null, null, 42, null, self::SECOND])]
    #[TestWith([['user_id' => 42, 'bot' => self::SECOND], null, 500, null, null, 500, self::SECOND])]
    #[TestWith([['chat_id' => 500, 'bot' => self::SECOND], 42, null, self::FIRST, 42, null, self::FIRST])]
    #[TestWith([['user_id' => 42, 'bot' => self::SECOND], null, null, self::FIRST, 42, null, self::FIRST])]
    #[TestWith([['chat_id' => 500, 'bot' => self::SECOND], null, null, null, null, 500, self::SECOND])]
    public function testRecipientAndBotPriorities(
        array|int|null $route,
        ?int $userId,
        ?int $chatId,
        ?int $botId,
        ?int $expectedUserId,
        ?int $expectedChatId,
        int $expectedBotId,
    ): void {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::FIRST => ['token' => 'token-first'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $fake = Max::fake();
        $message = new MaxMessage('hello');
        if ($userId !== null) {
            $message->toUser($userId);
        }
        if ($chatId !== null) {
            $message->toChat($chatId);
        }
        if ($botId !== null) {
            $message->bot($botId);
        }

        (new MaxChannel($this->application()))->send(new TestUser($route), new TestNotification($message));

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === $expectedBotId
            && ($request->query['user_id'] ?? null) === ($expectedUserId === null ? null : (string) $expectedUserId)
            && ($request->query['chat_id'] ?? null) === ($expectedChatId === null ? null : (string) $expectedChatId));
        $fake->assertSentCount(1);
    }

    public function testSendReturnsApiResultAndCanRestoreLinkPreview(): void
    {
        $fake = Max::fake();
        $channel = new MaxChannel($this->application());
        $message = (new MaxMessage('hello'))->disableLinkPreview()->disableLinkPreview(false);

        $result = $channel->send(new TestUser(42), new TestNotification($message));

        self::assertNotNull($result);
        self::assertSame('hello', $result->getMessage()->getText());
        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->query['user_id'] === '42' && ($request->query['disable_link_preview'] ?? null) !== 'true');
        $fake->assertSentCount(1);
    }
}
