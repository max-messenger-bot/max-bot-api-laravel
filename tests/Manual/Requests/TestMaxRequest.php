<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Manual\Requests;

use MaxMessenger\Laravel\Http\MiniApp\Requests\MaxAppRequest;
use MaxMessenger\Laravel\Support\PackageConfig;

use function app;

final class TestMaxRequest extends MaxAppRequest
{
    public static function configuredBotId(): ?int
    {
        $config = app(PackageConfig::class);

        return $config->integer('mini_app.auth_bot_id') ?? $config->integer('default');
    }

    protected function getRequestedBotId(): ?int
    {
        return self::configuredBotId();
    }
}
