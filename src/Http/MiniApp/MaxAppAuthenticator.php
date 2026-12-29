<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Http\MiniApp;

use Illuminate\Http\Request;
use MaxMessenger\Bot\Exception\MaxSignValidator\DataExpiredException;
use MaxMessenger\Bot\Exception\MaxSignValidator\EmptyDataException;
use MaxMessenger\Bot\Exception\MaxSignValidator\InvalidDataException;
use MaxMessenger\Bot\Exception\MaxSignValidator\InvalidHashException;
use MaxMessenger\Bot\Exception\MaxSignValidator\MaxSignValidatorException;
use MaxMessenger\Bot\Exception\MaxSignValidator\ModelValidationException;
use MaxMessenger\Laravel\Exceptions\MaxLogicException;
use MaxMessenger\Laravel\Http\MiniApp\Exceptions\MaxHttpException;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;

use function count;

/**
 * Проверяет данные запуска мини-приложения МАКС и формирует ответ при отказе.
 */
final readonly class MaxAppAuthenticator
{
    public const ATTRIBUTE = 'max_app_auth';

    public function __construct(
        private BotManagerService $bots,
        private PackageConfig $config,
    ) {}

    /**
     * Проверяет заголовок `X-Max-App-Auth`, сохраняет результат в атрибуте запроса и возвращает его.
     *
     * @param int|null $botId Идентификатор бота в МАКС или `null` для бота по умолчанию.
     * @param positive-int|null $maxAge Допустимый возраст данных в секундах или `null` для настройки пакета.
     * @throws MaxHttpException Если запрос нужно отклонить с HTTP 400 или 401.
     */
    public function authenticate(Request $request, ?int $botId = null, ?int $maxAge = null): VerifiedInitData
    {
        $headers = $request->headers->all('X-Max-App-Auth');
        if (count($headers) > 1) {
            throw MaxHttpException::badRequest(
                'invalid_header',
                'The X-Max-App-Auth header must appear only once.',
            );
        }

        $appData = $headers[0] ?? null;
        if ($appData === null || $appData === '') {
            throw MaxHttpException::unauthorized(
                'invalid_header',
                'The X-Max-App-Auth header is missing or empty.',
            );
        }

        $botId ??= $this->bots->defaultId();
        $validator = $this->bots->makeSignValidator($botId);
        $maxAge ??= $this->config->positiveInt('mini_app.init_data_max_age') ?? 86400;
        /** @psalm-suppress DocblockTypeContradiction */
        if ($maxAge < 1) {
            throw new MaxLogicException('The MAX app data max age must be a positive integer.');
        }

        try {
            $initData = $validator->validateAppData($appData, $maxAge);
        } catch (MaxSignValidatorException $exception) {
            throw match ($exception::class) {
                EmptyDataException::class => MaxHttpException::unauthorized(
                    'invalid_header',
                    'The X-Max-App-Auth header is missing or empty.',
                    $exception,
                ),
                InvalidDataException::class => MaxHttpException::badRequest(
                    'invalid_data',
                    'Malformed MAX app authorization data.',
                    $exception,
                ),
                InvalidHashException::class => MaxHttpException::unauthorized(
                    'invalid_hash',
                    'Invalid MAX app signature.',
                    $exception,
                ),
                DataExpiredException::class => MaxHttpException::unauthorized(
                    'data_expired',
                    'The MAX app authorization timestamp is invalid or expired.',
                    $exception,
                ),
                ModelValidationException::class => MaxHttpException::badRequest(
                    'invalid_model',
                    'Invalid MAX app data model.',
                    $exception,
                ),
                default => MaxHttpException::badRequest(
                    'invalid_data',
                    'Invalid MAX app authorization data.',
                    $exception,
                ),
            };
        }

        $result = new VerifiedInitData($initData, $botId);
        $request->attributes->set(self::ATTRIBUTE, $result);

        return $result;
    }
}
