<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Manual\HandlerConfigurators;

use MaxMessenger\Bot\MaxBot\Attribute\OnBotStarted;
use MaxMessenger\Bot\MaxBot\Attribute\OnMessageCreated;
use MaxMessenger\Bot\MaxBot\Event\BotStartedEvent;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;

use function mb_str_split;
use function sprintf;

final class EchoHandler
{
    #[OnBotStarted]
    public function greet(BotStartedEvent $event): void
    {
        $event->sendMessageToChat('Привет! Я повторяю текст сообщений.');
    }

    #[OnMessageCreated]
    public function repeat(MessageCreatedEvent $event): void
    {
        if (!$event->isChat() && !$event->isDialog()) {
            return;
        }

        $sender = $event->getUser();
        $text = $event->getMessage()->getText();
        if ($sender === null || $sender->isBot() || $text === '') {
            return;
        }

        $reply = sprintf(
            "ID пользователя: %d\nID чата: %d\nТип: %s\n\n%s",
            $event->requireUserId(),
            $event->getChatId(),
            $event->isDialog() ? 'диалог' : 'чат',
            $text,
        );

        /** @var list<non-empty-string> $parts */
        $parts = mb_str_split($reply, 4000);
        foreach ($parts as $part) {
            $event->reply($part, disableLinkPreview: true);
        }
    }
}
