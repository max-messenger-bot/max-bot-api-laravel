<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Support;

use MaxMessenger\Bot\Contract\BotConfiguratorInterface;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\MaxBot\Attribute\OnCommand;
use MaxMessenger\Bot\MaxBot\Attribute\OnMessageCreated;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;

final class EchoHandler implements BotConfiguratorInterface
{
    /**
     * @var list<int|string>
     */
    private static array $configured = [];

    public function __construct(
        private readonly int $botId,
    ) {}

    public function configure(MaxBot $bot): void
    {
        self::$configured[] = $this->botId;
        $bot->registerHandlersByAttributes($this);
    }

    /**
     * @return list<int|string>
     */
    public static function configured(): array
    {
        return self::$configured;
    }

    #[OnMessageCreated]
    public function echo(MessageCreatedEvent $event): void
    {
        $event->reply('echo: ' . $event->getMessage()->getText());
    }

    public static function reset(): void
    {
        self::$configured = [];
    }

    #[OnCommand('start')]
    public function start(MessageCreatedEvent $event): void
    {
        $event->reply('Привет!');
    }
}
