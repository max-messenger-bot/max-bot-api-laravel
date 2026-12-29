<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function strpos;
use function substr_count;

final class BotErrorOutputTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function commands(): iterable
    {
        yield 'me' => ['max:me', 'GET /me'];
        yield 'webhook list' => ['max:webhook:list', 'GET /subscriptions'];
        yield 'webhook delete' => ['max:webhook:delete', 'GET /subscriptions'];
        yield 'webhook check' => ['max:webhook:check', 'GET /subscriptions'];
    }

    #[DataProvider('commands')]
    public function testBotHeadingPrecedesError(string $command, string $endpoint): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main', 'name' => 'Проверяемый бот']]);
        Max::fake([
            $endpoint => FakeResponse::fromCallback(
                static fn(): never => throw new RuntimeException('API unavailable.'),
            ),
        ]);

        self::assertSame(1, Artisan::call($command, ['bot' => (string) self::MAIN]));
        $output = Artisan::output();
        $headingPosition = strpos($output, '[100 — Проверяемый бот]');
        $errorPosition = strpos($output, 'API unavailable.');

        self::assertIsInt($headingPosition);
        self::assertIsInt($errorPosition);
        self::assertLessThan($errorPosition, $headingPosition);
        self::assertSame(1, substr_count($output, '[100 — Проверяемый бот]'));
    }
}
