<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use MaxMessenger\Laravel\Services\MaxUploaderService;
use MaxMessenger\Uploader\MaxUploader as Uploader;

/**
 * Фасад загрузчика файлов бота по умолчанию для текущего запроса.
 *
 * @mixin Uploader
 * @method static void reset(int|null $id = null)
 * @method static Uploader viaBot(int|null $id = null)
 *
 * @see MaxUploaderService
 */
final class MaxUploader extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MaxUploaderService::class;
    }
}
