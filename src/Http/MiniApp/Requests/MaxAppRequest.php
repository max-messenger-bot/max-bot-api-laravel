<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Http\MiniApp\Requests;

use Illuminate\Foundation\Http\FormRequest;
use MaxMessenger\Bot\Model\MiniApp\InitData;
use MaxMessenger\Laravel\Exceptions\MaxLogicException;
use MaxMessenger\Laravel\Http\MiniApp\MaxAppAuthenticator;
use MaxMessenger\Laravel\Http\MiniApp\VerifiedInitData;

/**
 * Запрос мини-приложения МАКС с проверкой данных запуска до валидации полей запроса.
 */
class MaxAppRequest extends FormRequest
{
    private ?VerifiedInitData $result = null;

    /**
     * Возвращает идентификатор бота, токеном которого проверена подпись.
     */
    final public function getBotId(): int
    {
        return $this->getVerifiedInitData()->getBotId();
    }

    /**
     * Возвращает проверенные данные запуска мини-приложения.
     */
    final public function getInitData(): InitData
    {
        return $this->getVerifiedInitData()->getInitData();
    }

    /**
     * Возвращает результат проверки данных запуска мини-приложения.
     */
    final public function getVerifiedInitData(): VerifiedInitData
    {
        return $this->result ?? throw new MaxLogicException('MAX app authorization data has not been validated.');
    }

    /**
     * Использует уже проверенные данные запуска или проверяет их перед стандартной валидацией Laravel.
     */
    final public function validateResolved(): void
    {
        if (!isset($this->result)) {
            $botId = $this->getRequestedBotId();
            $result = $this->attributes->get(MaxAppAuthenticator::ATTRIBUTE);

            if (!$result instanceof VerifiedInitData || ($botId !== null && $result->getBotId() !== $botId)) {
                $maxAge = $this->getInitDataMaxAge();
                $result = $this->container->make(MaxAppAuthenticator::class)->authenticate($this, $botId, $maxAge);
            }

            $this->result = $result;
        }

        parent::validateResolved();
    }

    /**
     * @return positive-int|null Допустимый возраст данных в секундах или `null` для настройки пакета.
     */
    protected function getInitDataMaxAge(): ?int
    {
        return null;
    }

    /**
     * Возвращает идентификатор бота для проверки подписи или `null` для выбора бота по умолчанию.
     */
    protected function getRequestedBotId(): ?int
    {
        return null;
    }
}
