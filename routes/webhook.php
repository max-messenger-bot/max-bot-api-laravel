<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use MaxMessenger\Laravel\Http\Controllers\WebhookController;

/** @var string[]|string|null $middleware */
$middleware = config('max-bot.webhook.middleware');

Route::post('/{bot}', WebhookController::class)
    ->middleware($middleware ?? [])
    ->whereNumber('bot')
    ->name('max-bot.webhook');
