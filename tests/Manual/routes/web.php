<?php

declare(strict_types=1);

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;
use MaxMessenger\Laravel\Tests\Manual\Controllers\MaxAuthTestController;
use MaxMessenger\Laravel\Tests\Manual\Controllers\SendMessageController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** @var string|null $miniAppPath */
$miniAppPath = config('max-bot.mini_app.path');
if ($miniAppPath === null) {
    return;
}

Route::prefix($miniAppPath)->group(static function (): void {
    $render = static function (string $page): View {
        view()->addNamespace('manual', dirname(__DIR__) . '/resources/views');

        return view('manual::' . $page);
    };

    Route::get('/', static fn(): View => $render('home'))->name('test-app');
    Route::get('/assets/{asset}', static function (string $asset): BinaryFileResponse {
        $path = dirname(__DIR__) . '/resources/dist/' . $asset;
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => $asset === 'app.css' ? 'text/css' : 'text/javascript',
        ]);
    })->where('asset', 'app\.css|[a-zA-Z0-9-]+\.js')->name('test-app.assets');

    // Оба маршрута намеренно открыты всем, в том числе на публичном тестовом стенде.
    // Сервер разрешает отправку только получателям из настроенного тестового списка.
    // Отсутствие авторизации и ограничения частоты отправки предусмотрено для ручных тестов.
    Route::get('/messages', [SendMessageController::class, 'show'])->name('messages.index');
    Route::post('/messages', [SendMessageController::class, 'send'])->name('messages.send');

    Route::get('/tests', static fn(): View => $render('tests'))->name('test-app.tests');

    Route::prefix('tests')->name('test-app.tests.')->group(static function (): void {
        /** @var int|null $botId */
        $botId = config('max-bot.mini_app.auth_bot_id') ?? config('max-bot.default');
        $auth = $botId === null ? 'max.app.auth' : 'max.app.auth:' . $botId;

        Route::post('/direct', [MaxAuthTestController::class, 'direct'])->name('direct');
        Route::post('/middleware', [MaxAuthTestController::class, 'middleware'])->middleware($auth)->name('middleware');
        Route::post('/form-request', [MaxAuthTestController::class, 'testMaxRequest'])->name('form-request');
        Route::post('/middleware-request', [MaxAuthTestController::class, 'testMaxRequest'])
            ->middleware($auth)->name('middleware-request');
        Route::post('/middleware-max-request', [MaxAuthTestController::class, 'maxRequest'])
            ->middleware($auth)->name('middleware-max-request');
        Route::post('/default-bot', [MaxAuthTestController::class, 'maxRequest'])->name('default-bot');
        Route::post('/phone', [MaxAuthTestController::class, 'phone'])->middleware($auth)->name('phone');
    });
});
