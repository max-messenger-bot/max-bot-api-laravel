<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Laravel\Services\MaxService;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;

/**
 * Фасад API бота по умолчанию для текущего запроса.
 *
 * @mixin MaxApiClient
 * @method static MaxFake fake(array<string, FakeResponse> $responses = [])
 * @method static void setDefaultBot(int|null $id)
 * @method static MaxApiClient viaBot(int|null $id = null)
 *
 * @see MaxService
 */
final class Max extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MaxService::class;
    }
}
