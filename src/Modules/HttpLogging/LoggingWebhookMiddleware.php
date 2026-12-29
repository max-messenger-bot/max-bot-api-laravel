<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Modules\HttpLogging;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Laravel\Support\PackageConfig;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function filter_var;
use function is_int;
use function is_string;
use function mb_strlen;
use function mb_substr;
use function str_repeat;
use function strtolower;

use const FILTER_VALIDATE_INT;

/**
 * Записывает входящий запрос Webhook и результат его обработки в отдельный файл.
 */
final readonly class LoggingWebhookMiddleware
{
    use WritesHttpLogFiles;

    public function __construct(
        private Application $app,
        private PackageConfig $config,
    ) {}

    /**
     * Передаёт запрос дальше и записывает результат, если логирование Webhook включено.
     *
     * @param Closure(Request): Response $next Следующий обработчик запроса.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->config->boolean('modules.http_logging.webhook_log_enabled') !== true) {
            return $next($request);
        }

        $bot = $request->route('bot');
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->log($request, $bot, $exception);

            throw $exception;
        }

        $this->log($request, $bot, $response);

        return $response;
    }

    private function formatHeaders(HeaderBag $headers): string
    {
        $secretHeader = strtolower(MaxBot::SECRET_HEADER);
        $data = '';
        foreach ($headers->all() as $name => $values) {
            $normalizedName = strtolower($name);
            foreach ($values as $value) {
                if ($normalizedName === $secretHeader && $value !== null && mb_strlen($value, 'UTF-8') > 2) {
                    $value = '***' . mb_substr($value, -2, encoding: 'UTF-8');
                }
                $data .= $name . ': ' . ($value ?? '') . "\n";
            }
        }

        return $data;
    }

    private function log(Request $request, mixed $bot, Response|Throwable $result): void
    {
        try {
            $content = $request->getContent();
            $data = $request->getMethod() . ' ' . $request->getUri() . "\n"
                . $this->formatHeaders($request->headers) . "\n"
                . ($content === '' ? '[NO BODY]' : $content) . "\n"
                . str_repeat('=', 80) . "\n";

            if ($result instanceof Throwable) {
                $data .= (string) $result . "\n";
            } else {
                $content = $result->getContent();
                $body = match ($content) {
                    false => '[NO BODY]',
                    '' => '[EMPTY BODY]',
                    default => $content,
                };
                $data .= 'HTTP ' . $result->getStatusCode() . "\n"
                    . $this->formatHeaders($result->headers) . "\n" . $body;
            }

            $directory = $this->app->storagePath('max/logs/webhooks');
            if (is_string($bot)) {
                $bot = filter_var($bot, FILTER_VALIDATE_INT);
            }

            $this->writeLogFile($directory, is_int($bot) ? $bot : 'unknown', $data);
        } catch (Throwable $exception) {
            $this->config->getSafeExceptionHandler()->report($exception);
        }
    }
}
