<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Exceptions;

use function sprintf;

/**
 * Бот с указанным идентификатором не найден либо бот по умолчанию нельзя определить.
 */
final class BotNotFoundException extends MaxRuntimeException
{
    public static function defaultNotResolved(): self
    {
        return new self('Cannot resolve the default bot. Set max-bot.default or pass the bot ID.');
    }

    public static function forId(int $id): self
    {
        return new self(sprintf('Bot %d is not found.', $id));
    }
}
