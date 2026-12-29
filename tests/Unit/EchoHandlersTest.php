<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\MaxBot\Event\BaseEvent;
use MaxMessenger\Bot\MaxBot\Event\BotStartedEvent;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Manual\HandlerConfigurators\EchoHandler as ManualEchoHandler;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\TestCase;

use function implode;
use function mb_strlen;
use function str_repeat;

final class EchoHandlersTest extends TestCase
{
    public function testManualHandlerGreetsTheChatThatStartedTheBot(): void
    {
        $fake = Max::fake();
        $update = Update::newFromData([
            'update_type' => 'bot_started',
            'timestamp' => 1700000000000,
            'chat_id' => 500,
            'user' => [
                'user_id' => 42,
                'first_name' => 'Ivan',
                'is_bot' => false,
                'last_activity_time' => 1700000000000,
            ],
        ]);
        $event = BaseEvent::new($update, $this->manager()->api(), []);
        self::assertInstanceOf(BotStartedEvent::class, $event);

        (new ManualEchoHandler())->greet($event);

        $fake->assertMessageSent(
            static fn(RecordedRequest $request): bool
                => $request->query['chat_id'] === '500'
                && $request->getText() === 'Привет! Я повторяю текст сообщений.',
        );
    }

    public function testManualHandlerSplitsLongRepliesAndDisablesLinkPreviews(): void
    {
        $fake = Max::fake();
        $text = str_repeat('я', 4000);

        (new ManualEchoHandler())->repeat($this->messageEvent($text));

        $requests = $fake->recorded('POST /messages');
        self::assertCount(2, $requests);
        $replies = [];
        foreach ($requests as $request) {
            self::assertSame('500', $request->query['chat_id']);
            self::assertSame('true', $request->query['disable_link_preview']);
            $reply = $request->getText();
            self::assertNotNull($reply);
            self::assertLessThanOrEqual(4000, mb_strlen($reply));
            $replies[] = $reply;
        }
        self::assertSame(
            "ID пользователя: 42\nID чата: 500\nТип: диалог\n\n" . $text,
            implode('', $replies),
        );
    }

    public function testSupportHandlerRepliesToMessagesAndGreetsOnStart(): void
    {
        $fake = Max::fake();
        $handler = new EchoHandler(self::MAIN);

        $handler->echo($this->messageEvent('hello'));
        $handler->start($this->messageEvent('/start'));

        $fake->assertMessageSent('echo: hello');
        $fake->assertMessageSent('Привет!');
        $fake->assertSentCount(2);
    }

    private function messageEvent(string $text): MessageCreatedEvent
    {
        $event = BaseEvent::new(Update::newFromData(self::messageCreated($text)), $this->manager()->api(), []);
        self::assertInstanceOf(MessageCreatedEvent::class, $event);

        return $event;
    }
}
