<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Exceptions;

use Throwable;

/**
 * Временный сбой при приёме или обработке события, допускающий повторную попытку.
 *
 * Используется, когда повторная обработка безопасна для пользователя бота.
 */
interface TemporaryFailureExceptionInterface extends Throwable {}
