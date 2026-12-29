<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Services;

use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Exceptions\UploaderNotInstalledException;
use MaxMessenger\Uploader\MaxMultipartFormUploader;
use SplObjectStorage;

use function class_exists;

/**
 * Предоставляет multipart-загрузчик для бота, выбранного через MaxService.
 *
 * @mixin MaxMultipartFormUploader
 */
final class MaxMultipartFormUploaderService
{
    /**
     * @var SplObjectStorage<MaxApiClient, MaxMultipartFormUploader>
     */
    private SplObjectStorage $uploaders;

    public function __construct(
        private readonly MaxService $max,
    ) {
        if (!class_exists(MaxMultipartFormUploader::class)) {
            throw new UploaderNotInstalledException();
        }

        $this->uploaders = new SplObjectStorage();
    }

    public function __call(string $method, array $arguments): mixed
    {
        return $this->viaBot()->$method(...$arguments);
    }

    /**
     * Удаляет из кеша загрузчик указанного бота.
     *
     * При `null` сбрасывается загрузчик текущего бота по умолчанию.
     *
     * @throws BotNotFoundException Если токен бота не найден или бот по умолчанию нельзя определить.
     */
    public function reset(?int $id = null): void
    {
        $api = $this->max->viaBot($id);
        unset($this->uploaders[$api]);
    }

    /**
     * Возвращает multipart-загрузчик указанного бота или бота по умолчанию для текущего запроса.
     *
     * При `null` используется бот по умолчанию.
     *
     * @throws BotNotFoundException Если токен бота не найден или бот по умолчанию нельзя определить.
     */
    public function viaBot(?int $id = null): MaxMultipartFormUploader
    {
        $api = $this->max->viaBot($id);

        return $this->uploaders[$api] ??= new MaxMultipartFormUploader($api);
    }
}
