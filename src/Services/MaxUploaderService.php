<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Services;

use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Exceptions\UploaderNotInstalledException;
use MaxMessenger\Uploader\MaxUploader;
use SplObjectStorage;

use function class_exists;

/**
 * Предоставляет загрузчик файлов для бота, выбранного через MaxService.
 *
 * @mixin MaxUploader
 */
final class MaxUploaderService
{
    /**
     * @var SplObjectStorage<MaxApiClient, MaxUploader>
     */
    private SplObjectStorage $uploaders;

    public function __construct(
        private readonly MaxService $max,
    ) {
        if (!class_exists(MaxUploader::class)) {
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
     * Возвращает загрузчик указанного бота или бота по умолчанию для текущего запроса.
     *
     * При `null` используется бот по умолчанию.
     *
     * @throws BotNotFoundException Если токен бота не найден или бот по умолчанию нельзя определить.
     */
    public function viaBot(?int $id = null): MaxUploader
    {
        $api = $this->max->viaBot($id);

        return $this->uploaders[$api] ??= new MaxUploader($api);
    }
}
