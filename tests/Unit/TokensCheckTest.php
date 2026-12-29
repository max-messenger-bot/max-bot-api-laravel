<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\Contract\Http\HttpResponseInterface;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use RuntimeException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;

final class TokensCheckTest extends TestCase
{
    public function testCanSelectOneBot(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(self::SECOND))]);

        $this->command('max:tokens:check', ['bot' => '102'])->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::SECOND);
    }

    public function testIgnoresMissingTokens(): void
    {
        $this->setBots([
            self::FIRST => ['token' => null],
            self::SECOND => ['token' => ''],
        ]);
        $fake = Max::fake();

        $this->expectException(ConsoleRuntimeException::class);
        $this->expectExceptionMessage('Нет ботов с настроенным токеном.');

        try {
            $this->command('max:tokens:check')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testListsOnlyInvalidTokensAndContinuesChecking(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'invalid-token', 'name' => 'Битый токен'],
            self::SECOND => ['token' => 'token-2', 'name' => 'Рабочий токен'],
        ]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(
                static function (RecordedRequest $request): array|HttpResponseInterface {
                    if ($request->botId === self::FIRST) {
                        return MaxFake::createJsonResponse(
                            ['code' => 'verify.token', 'message' => 'Invalid access_token.'],
                            401,
                        );
                    }

                    return self::botInfo($request->botId);
                },
            ),
        ]);

        $this
            ->command('max:tokens:check')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Проблема'],
                [['101', 'Битый токен', '[verify.token] Invalid access_token.']],
                tableStyle: 'box',
            )
            ->doesntExpectOutputToContain('invalid-token')
            ->doesntExpectOutputToContain('token-2')
            ->doesntExpectOutputToContain('Рабочий токен')
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    public function testMatchingTokenReportsSuccess(): void
    {
        Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN))]);

        $this
            ->command('max:tokens:check')
            ->expectsOutputToContain('Проблем с токенами не обнаружено.')
            ->assertSuccessful();
    }

    public function testReportsTokenOfAnotherBot(): void
    {
        Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(999))]);

        $this
            ->command('max:tokens:check')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Проблема'],
                [['100', '', 'Токен принадлежит боту 999']],
                tableStyle: 'box',
            )
            ->assertFailed();
    }

    public function testRequestFailureDoesNotMarkTokenAsInvalid(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(static function (RecordedRequest $request): array {
                if ($request->botId === self::FIRST) {
                    throw new RuntimeException('Network error with token-1');
                }

                return self::botInfo($request->botId);
            }),
        ]);

        $this
            ->command('max:tokens:check')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Проблема'],
                [['101', '', 'Не удалось проверить токен']],
                tableStyle: 'box',
            )
            ->doesntExpectOutputToContain('Некорректный токен')
            ->doesntExpectOutputToContain('token-1')
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    /**
     * @return array<string, mixed>
     */
    private static function botInfo(int $id): array
    {
        return ['user_id' => $id, 'first_name' => 'Bot', 'is_bot' => true, 'last_activity_time' => 0];
    }
}
