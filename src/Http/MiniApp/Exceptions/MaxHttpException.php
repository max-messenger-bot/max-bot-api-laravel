<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Http\MiniApp\Exceptions;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * HTTP-ошибка пакета с кодом и сообщением в JSON-ответе.
 *
 * @method JsonResponse getResponse()
 */
final class MaxHttpException extends HttpResponseException
{
    private function __construct(string $code, string $message, int $status, ?Throwable $previous)
    {
        parent::__construct(new JsonResponse(['code' => $code, 'message' => $message], $status), $previous);

        $this->message = "$code: $message";
    }

    /**
     * Создаёт исключение с HTTP 400 для некорректных данных запроса.
     *
     * @param string $code Машинный код причины отказа.
     * @param string $message Сообщение для клиента.
     * @param Throwable|null $previous Исходное исключение, если оно было выброшено.
     */
    public static function badRequest(string $code, string $message, ?Throwable $previous = null): self
    {
        return new self($code, $message, Response::HTTP_BAD_REQUEST, $previous);
    }

    /**
     * @return string Машинный код причины отказа из поля `code` JSON-ответа.
     */
    public function getJsonCode(): string
    {
        /** @psalm-suppress MixedArrayAccess, MixedReturnStatement */
        return $this->getResponse()->getOriginalContent()['code'];
    }

    /**
     * @return string Сообщение для клиента из поля `message` JSON-ответа.
     */
    public function getJsonMessage(): string
    {
        /** @psalm-suppress MixedArrayAccess, MixedReturnStatement */
        return $this->getResponse()->getOriginalContent()['message'];
    }

    /**
     * @return int HTTP-статус ответа.
     */
    public function getStatusCode(): int
    {
        return $this->getResponse()->getStatusCode();
    }

    /**
     * Создаёт исключение с HTTP 401 при отказе в аутентификации.
     *
     * @param string $code Машинный код причины отказа.
     * @param string $message Сообщение для клиента.
     * @param Throwable|null $previous Исходное исключение, если оно было выброшено.
     */
    public static function unauthorized(string $code, string $message, ?Throwable $previous = null): self
    {
        return new self($code, $message, Response::HTTP_UNAUTHORIZED, $previous);
    }
}
