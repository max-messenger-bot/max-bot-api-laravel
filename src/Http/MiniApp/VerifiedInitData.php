<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Http\MiniApp;

use MaxMessenger\Bot\Model\MiniApp\InitData;

/**
 * Результат проверки данных запуска мини-приложения МАКС.
 */
final readonly class VerifiedInitData
{
    public function __construct(
        private InitData $initData,
        private int $botId,
    ) {}

    /**
     * Возвращает идентификатор бота, токеном которого проверена подпись.
     */
    public function getBotId(): int
    {
        return $this->botId;
    }

    /**
     * Возвращает проверенные данные запуска мини-приложения.
     */
    public function getInitData(): InitData
    {
        return $this->initData;
    }
}
