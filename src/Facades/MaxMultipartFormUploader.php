<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use MaxMessenger\Laravel\Services\MaxMultipartFormUploaderService;
use MaxMessenger\Uploader\MaxMultipartFormUploader as Uploader;

/**
 * Фасад multipart-загрузчика файлов бота по умолчанию для текущего запроса.
 *
 * @mixin Uploader
 * @method static void reset(int|null $id = null)
 * @method static Uploader viaBot(int|null $id = null)
 *
 * @see MaxMultipartFormUploaderService
 */
final class MaxMultipartFormUploader extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MaxMultipartFormUploaderService::class;
    }
}
