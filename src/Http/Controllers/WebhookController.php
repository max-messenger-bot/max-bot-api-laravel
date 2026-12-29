<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\LogManager;
use JsonException;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Exceptions\MaxRuntimeException;
use MaxMessenger\Laravel\Exceptions\TemporaryFailureExceptionInterface;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Update\UpdateDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function filter_var;
use function is_int;
use function json_decode;
use function json_encode;
use function ltrim;

use const FILTER_VALIDATE_INT;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Принимает Webhook-запросы МАКС.
 *
 * Коды ответа:
 * - 200 — запрос принят;
 * - 404 — ошибка поиска бота, создания API-клиента или проверки запроса;
 * - 500 — ошибка разбора JSON или проброшенное исключение без признака временного сбоя при обработке
 *   обновления либо постановке в очередь;
 * - 503 — проброшенное исключение, реализующее TemporaryFailureExceptionInterface.
 *
 * Отклонённые запросы записывает в лог.
 */
final readonly class WebhookController
{
    public function __construct(
        private PackageConfig $config,
        private LogManager $logs,
    ) {}

    public function __invoke(
        Request $request,
        BotManagerService $manager,
        UpdateDispatcherInterface $dispatcher,
        string $bot,
    ): Response {
        try {
            $botId = filter_var($bot, FILTER_VALIDATE_INT);
            $definition = is_int($botId) ? $manager->find($botId) : null;
            if ($definition === null || !$definition->hasToken() || !$definition->hasSecret()) {
                throw new MaxRuntimeException('Bot is not found, has no token or has no Webhook secret.');
            }

            $maxBot = new MaxBot($manager->api($definition->id), $definition->getSecret());

            $requestHeaders = $request->headers;
            $contentLength = $requestHeaders->get(MaxBot::CONTENT_LENGTH_HEADER) ?? '';
            $maxBot->validateRequestHeaders(
                $request->method(),
                $requestHeaders->get(MaxBot::CONTENT_TYPE_HEADER) ?? '',
                $contentLength,
                $requestHeaders->get(MaxBot::SECRET_HEADER) ?? '',
            );
            $content = $request->getContent();
            MaxBot::validateRequestBody($content, $contentLength);
        } catch (Throwable $exception) {
            return $this->rejectRequest($request, $bot, $exception, 404);
        }

        try {
            $update = Update::newFromJson($content);
        } catch (Throwable $exception) {
            return $this->rejectRequest($request, $bot, $exception, 500);
        }

        $status = 200;
        try {
            $dispatcher->dispatch($definition->id, $update);
        } catch (Throwable $exception) {
            $status = $exception instanceof TemporaryFailureExceptionInterface ? 503 : 500;
            $this->config->getSafeExceptionHandler()->report($exception);
        }

        return new Response('', $status);
    }

    private function formatLogBody(string $body): string
    {
        try {
            return json_encode(
                json_decode($body, flags: JSON_THROW_ON_ERROR),
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            return $body;
        }
    }

    private function getLogger(): LoggerInterface
    {
        $channel = $this->config->string('webhook.log_channel');

        return $channel !== null ? $this->logs->channel($channel) : $this->config->getLogger();
    }

    private function rejectRequest(Request $request, string $bot, Throwable $exception, int $status): Response
    {
        try {
            $context = [
                'bot' => $bot,
                'request' => $request->method() . ' /' . ltrim($request->path(), '/'),
                'status' => $status,
                'ip' => $request->ip(),
            ];
            $body = match ($this->config->string('webhook.log_body') ?? 'none') {
                'none' => null,
                'raw' => $request->getContent(),
                'pretty' => $this->formatLogBody($request->getContent()),
                default => throw new ConfigurationException('max-bot.webhook.log_body must be none, raw or pretty.'),
            };
            if ($body !== null) {
                $context['body'] = $body;
            }
            $context['exception'] = $exception;

            $level = $this->config->string('webhook.log_level') ?? 'warning';
            $this->getLogger()->log($level, 'MAX Webhook request rejected.', $context);
        } catch (Throwable $loggingException) {
            $this->config->getSafeExceptionHandler()->report($loggingException);
        }

        return new Response('', $status);
    }
}
