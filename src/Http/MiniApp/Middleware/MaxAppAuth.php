<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Http\MiniApp\Middleware;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Http\MiniApp\MaxAppAuthenticator;
use Symfony\Component\HttpFoundation\Response;

use function filter_var;

use const FILTER_VALIDATE_INT;

/**
 * Проверяет данные запуска мини-приложения MAX из заголовка `X-Max-App-Auth`.
 */
final readonly class MaxAppAuth
{
    public function __construct(
        private MaxAppAuthenticator $authenticator,
    ) {}

    /**
     * Сохраняет результат проверки в атрибуте запроса `max_app_auth` или возвращает HTTP 400/401.
     *
     * @param Closure(Request): Response $next Следующий обработчик запроса.
     * @param string|null $botId Идентификатор бота или пустое значение для бота по умолчанию.
     * @param string|null $maxAge Допустимый возраст данных в секундах или пустое значение для настройки пакета.
     */
    public function handle(Request $request, Closure $next, ?string $botId = null, ?string $maxAge = null): Response
    {
        $id = $botId !== null && $botId !== ''
            ? filter_var($botId, FILTER_VALIDATE_INT)
            : null;
        if ($id === false) {
            throw new ConfigurationException('The MAX app auth middleware bot ID must be an integer.');
        }

        $age = $maxAge !== null && $maxAge !== ''
            ? filter_var($maxAge, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : null;
        if ($age === false) {
            throw new ConfigurationException('The MAX app auth middleware max age must be a positive integer.');
        }

        try {
            $this->authenticator->authenticate($request, $id, $age);
        } catch (HttpResponseException $exception) {
            return $exception->getResponse();
        }

        return $next($request);
    }
}
