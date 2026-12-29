<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ManualRoutesTest extends TestCase
{
    /**
     * @return iterable<string, array{int|null, int|null, string}>
     */
    public static function authenticationBots(): iterable
    {
        yield 'explicit bot' => [self::FIRST, self::MAIN, 'max.app.auth:' . self::FIRST];
        yield 'default bot' => [null, self::MAIN, 'max.app.auth:' . self::MAIN];
        yield 'no configured bot' => [null, null, 'max.app.auth'];
    }

    public function testDoesNotRegisterRoutesWithoutMiniAppPath(): void
    {
        $this->config()->set('max-bot.mini_app.path', null);

        require __DIR__ . '/../Manual/routes/web.php';

        $this->postJson('/manual/tests/middleware')->assertNotFound();
    }

    #[DataProvider('authenticationBots')]
    public function testSelectsAuthenticationBotFromConfiguration(
        ?int $configuredBotId,
        ?int $defaultBotId,
        string $expectedMiddleware,
    ): void {
        $this->config()->set('max-bot.mini_app.path', 'manual');
        $this->config()->set('max-bot.mini_app.auth_bot_id', $configuredBotId);
        $this->config()->set('max-bot.default', $defaultBotId);

        require __DIR__ . '/../Manual/routes/web.php';

        $route = Route::getRoutes()->match(Request::create('/manual/tests/middleware', 'POST'));
        self::assertSame([$expectedMiddleware], $route->middleware());
    }
}
