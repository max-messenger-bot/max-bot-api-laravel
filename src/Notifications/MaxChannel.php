<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Notifications;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use MaxMessenger\Bot\Model\Response\SendMessageResult;
use MaxMessenger\Laravel\Exceptions\MaxLogicException;
use MaxMessenger\Laravel\Services\BotManagerService;
use Throwable;
use UnexpectedValueException;

use function is_array;
use function is_int;
use function is_string;
use function method_exists;
use function sprintf;

/**
 * Канал уведомлений `max`.
 *
 * Для отправки уведомления требуется метод `toMax(object $notifiable): MaxMessage|string`.
 * Получатель берётся из сообщения ({@see MaxMessage::toUser()}, {@see MaxMessage::toChat()}) либо
 * из `routeNotificationForMax()`: идентификатор пользователя или массив с ключами `user_id`/`chat_id` и `bot`.
 * Если получателя нет, уведомление не отправляется.
 */
final readonly class MaxChannel
{
    public function __construct(
        private Container $container,
    ) {}

    /**
     * Отправляет уведомление в МАКС.
     *
     * При ошибке подготовки запроса или его отправки вызывает событие {@see NotificationFailed}
     * и повторно выбрасывает исходное исключение.
     */
    public function send(object $notifiable, Notification $notification): ?SendMessageResult
    {
        try {
            if (!method_exists($notification, 'toMax')) {
                throw new MaxLogicException(sprintf('Notification %s has no toMax() method.', $notification::class));
            }

            $message = $this->normalizeMessage($notification->toMax($notifiable), $notification);

            [$userId, $chatId, $botId] = $this->recipient($notifiable, $notification, $message);
            if ($userId === null && $chatId === null) {
                return null;
            }

            $api = $this->container->make(BotManagerService::class)->api($botId);
            $body = $message->toMessageBody($this->container->make(ViewFactory::class));

            return $api->sendMessage($userId, $chatId, $body, $message->isLinkPreviewDisabled());
        } catch (Throwable $exception) {
            $event = new NotificationFailed($notifiable, $notification, 'max', ['exception' => $exception]);
            $this->container->make(Dispatcher::class)->dispatch($event);

            throw $exception;
        }
    }

    private function normalizeMessage(mixed $message, Notification $notification): MaxMessage
    {
        if (is_string($message)) {
            $message = new MaxMessage($message);
        } elseif (!$message instanceof MaxMessage) {
            throw new UnexpectedValueException(
                sprintf('%s::toMax() must return %s or string.', $notification::class, MaxMessage::class),
            );
        }

        return $message;
    }

    /**
     * @return array{int|null, int|null, int|null} Идентификаторы пользователя, чата и бота.
     */
    private function recipient(object $notifiable, Notification $notification, MaxMessage $message): array
    {
        if ($message->getBotId() !== null && ($message->getUserId() !== null || $message->getChatId() !== null)) {
            return [$message->getUserId(), $message->getChatId(), $message->getBotId()];
        }

        /** @var mixed $route */
        $route = method_exists($notifiable, 'routeNotificationFor')
            ? $notifiable->routeNotificationFor('max', $notification)
            : null;

        if ($route === null || is_int($route)) {
            $route = ['user_id' => $route];
        } elseif (!is_array($route)) {
            throw new UnexpectedValueException('MAX notification route must be an int, array or null.');
        }

        foreach (['user_id', 'chat_id', 'bot'] as $key) {
            $value = $route[$key] ?? null;
            if ($value !== null && !is_int($value)) {
                throw new UnexpectedValueException(
                    sprintf('MAX notification route "%s" must be an int or null.', $key),
                );
            }
        }

        /** @var array{user_id?: int|null, chat_id?: int|null, bot?: int|null} $route */
        $botId = $message->getBotId() ?? $route['bot'] ?? null;

        return $message->getUserId() !== null || $message->getChatId() !== null
            ? [$message->getUserId(), $message->getChatId(), $botId]
            : [$route['user_id'] ?? null, $route['chat_id'] ?? null, $botId];
    }
}
