<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use MaxMessenger\Bot\Contract\Http\HttpResponseInterface;
use MaxMessenger\Bot\Model\Enum\UpdateType;
use MaxMessenger\Laravel\Events\UpdateReceived;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Jobs\ProcessUpdate;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\RetryableTestException;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use TypeError;

use function array_column;
use function array_key_exists;
use function array_reverse;
use function array_shift;
use function count;
use function implode;
use function str_contains;

final class ConsoleTest extends TestCase
{
    /**
     * @return iterable<string, array{Throwable, int}>
     */
    public static function processingExceptions(): iterable
    {
        yield 'HTTP 404' => [new HttpException(404, 'Not found.'), 500];
        yield 'HTTP 503' => [new HttpException(503, 'Unavailable.'), 500];
        yield 'console 500' => [new ConsoleRuntimeException('Handler failed.', 500), 500];
        yield 'console 503' => [new ConsoleRuntimeException('Unavailable.', 503), 500];
        yield 'temporary failure' => [new RetryableTestException('Try again later.'), 503];
    }

    /**
     * @return iterable<string, array{list<string>|null, list<string>|null, list<string>|null}>
     */
    public static function subscriptionTypes(): iterable
    {
        yield 'different order' => [
            ['message_created', 'message_callback'],
            ['message_callback', 'message_created'],
            ['message_created', 'message_callback'],
        ];
        yield 'API default' => [null, null, null];
        yield 'empty events' => [[], [], null];
    }

    public function testAllCannotBeCombinedWithBotArgumentForInteractiveCommand(): void
    {
        $fake = Max::fake();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Аргумент bot и опцию --all нельзя указывать одновременно.');

        try {
            $this->command('max:me', ['bot' => '100', '--all' => true])->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testBotsCommandInformsWhenNoBotsAreConfigured(): void
    {
        $this->setBots([]);

        $this
            ->command('max:bots')
            ->expectsOutputToContain('INFO  Боты не настроены')
            ->assertSuccessful();
    }

    public function testBotsCommandListsBots(): void
    {
        $this
            ->command('max:bots')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Токен задан', 'Секретное слово', 'По умолчанию'],
                [['100', '', 'да', 'да', 'да']],
                tableStyle: 'box',
            )
            ->assertSuccessful();
    }

    public function testBotsCommandListsBotsWithoutDefault(): void
    {
        $this->config()->set('max-bot.default', null);
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);

        $this
            ->command('max:bots')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Токен задан', 'Секретное слово', 'По умолчанию'],
                [['101', '', 'да', 'нет', 'нет'], ['102', '', 'да', 'нет', 'нет']],
                tableStyle: 'box',
            )
            ->assertSuccessful();
    }

    public function testCommandsCheckCanSelectOneBot(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'commands' => ['start' => 'Начать']],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake();

        $this
            ->command('max:commands:check', ['bot' => '101'])
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Причина'],
                [['101', '', 'Команды не установлены']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::FIRST);
    }

    public function testCommandsCheckContinuesAfterApiFailure(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать']);
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(static function (RecordedRequest $request): array {
                if ($request->botId === self::FIRST) {
                    throw new RuntimeException('API unavailable.');
                }

                return self::botInfo($request->botId);
            }),
        ]);

        $this
            ->command('max:commands:check')
            ->expectsOutputToContain('[101] API unavailable.')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Причина'],
                [['102', '', 'Команды не установлены']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    public function testCommandsCheckContinuesAfterInvalidCommandDescription(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'commands' => ['test' => []]],
            self::SECOND => ['token' => 'token-2', 'commands' => ['help' => 'Помощь']],
        ]);
        $fake = Max::fake();

        $this
            ->command('max:commands:check')
            ->expectsOutputToContain('ERROR  [101] Описание команды "test" должно быть строкой или null.')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Причина'],
                [['102', '', 'Команды не установлены']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::SECOND);
    }

    public function testCommandsCheckIgnoresBotsWithoutTokens(): void
    {
        $this->setBots([self::MAIN => ['token' => null, 'commands' => ['start' => 'Начать']]]);
        $fake = Max::fake();

        $this->expectException(ConsoleRuntimeException::class);
        $this->expectExceptionMessage('Нет ботов с настроенным токеном.');

        try {
            $this->command('max:commands:check')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testCommandsCheckIgnoresMissingDescriptions(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать', 'help' => '', 'about' => null, 'empty' => null]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'commands' => [
                    ['name' => 'start', 'description' => 'Начать'],
                    ['name' => 'help'],
                    ['name' => 'about'],
                    ['name' => 'empty'],
                ],
            ]),
        ]);

        $this
            ->command('max:commands:check')
            ->expectsOutputToContain('Команды всех доступных ботов совпадают с настройками.')
            ->assertSuccessful();

        $fake->assertSentCount(1);
    }

    public function testCommandsCheckInformsWhenNoBotsAreConfigured(): void
    {
        $this->setBots([]);
        $fake = Max::fake();
        $this->expectException(ConsoleRuntimeException::class);
        $this->expectExceptionMessage('Нет ботов с настроенным токеном.');

        try {
            $this->command('max:commands:check')->run();
        } finally {
            $fake->assertNothingSent();
        }
    }

    public function testCommandsCheckListsOnlyBotsWithDifferentCommands(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать']);
        $this->setBots([
            101 => ['token' => 'token-1', 'name' => 'Совпадает'],
            102 => ['token' => 'token-2', 'name' => 'Добавление', 'commands' => ['help' => 'Помощь']],
            103 => ['token' => 'token-3', 'name' => 'Удаление', 'commands' => []],
            104 => ['token' => 'token-4', 'name' => 'Описание', 'commands' => ['start' => 'Старт']],
            105 => ['token' => null, 'name' => 'Без токена'],
        ]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(static fn(RecordedRequest $request): array
                => self::botInfo($request->botId) + ['commands' => [['name' => 'start', 'description' => 'Начать']]]),
        ]);

        $this
            ->command('max:commands:check')
            ->expectsTable(['ID бота', 'Имя бота', 'Причина'], [
                ['102', 'Добавление', 'Команды отличаются'],
                ['103', 'Удаление', 'Ожидалось отсутствие команд'],
                ['104', 'Описание', 'Команды отличаются'],
            ], tableStyle: 'box')
            ->assertFailed();

        $fake->assertSentCount(4);
        $fake->assertNotSent('PATCH /me/commands');
    }

    public function testCommandsCheckRejectsEmptyCommandName(): void
    {
        $this->config()->set('max-bot.commands', ['' => 'Ошибка']);
        $fake = Max::fake();

        $this
            ->command('max:commands:check')
            ->expectsOutputToContain('ERROR  [100] Имя команды не может быть пустым.')
            ->assertSuccessful();

        $fake->assertNothingSent();
    }

    public function testCommandsCheckReportsErrorAndContinuesChecking(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(static function (RecordedRequest $request): array {
                if ($request->botId === self::FIRST) {
                    throw new TypeError('Invalid API response type.');
                }

                return self::botInfo($request->botId);
            }),
        ]);

        $this
            ->command('max:commands:check')
            ->expectsOutputToContain('[101] Invalid API response type.')
            ->expectsOutputToContain('Команды всех доступных ботов совпадают с настройками.')
            ->assertSuccessful();

        $fake->assertSentCount(2);
    }

    public function testCommandsCheckReportsIncorrectCommandOrder(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать', 'help' => 'Помощь']);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'commands' => [
                    ['name' => 'help', 'description' => 'Помощь'],
                    ['name' => 'start', 'description' => 'Начать'],
                ],
            ]),
        ]);

        $this
            ->command('max:commands:check')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Причина'],
                [['100', '', 'Некорректный порядок команд']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(1);
        $fake->assertNotSent('PATCH /me/commands');
    }

    public function testCommandsCheckReportsMatchingCommandsDespiteApiFailure(): void
    {
        Max::fake([
            'GET /me' => FakeResponse::fromCallback(static function (): never {
                throw new RuntimeException('API unavailable.');
            }),
        ]);

        $this
            ->command('max:commands:check')
            ->expectsOutputToContain('[100] API unavailable.')
            ->expectsOutputToContain('Команды всех доступных ботов совпадают с настройками.')
            ->assertSuccessful();
    }

    public function testCommandsCheckReportsMatchingCommandsDespiteInvalidToken(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'invalid-token', 'name' => 'Битый токен'],
            self::SECOND => ['token' => 'token-2'],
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
            ->command('max:commands:check')
            ->expectsOutputToContain('[101 — Битый токен] Invalid access_token.')
            ->expectsOutputToContain('Команды всех доступных ботов совпадают с настройками.')
            ->assertSuccessful();

        $fake->assertSentCount(2);
    }

    public function testCommandsSyncContinuesAfterEmptyCommandName(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'commands' => ['start' => 'Начать', '' => 'Ошибка']],
            self::SECOND => ['token' => 'token-2', 'commands' => ['help' => 'Помощь']],
        ]);
        $fake = Max::fake();

        $this
            ->command('max:commands:sync', ['--all' => true])
            ->expectsOutputToContain('[101] Имя команды не может быть пустым.')
            ->doesntExpectOutputToContain('[101] Команд загружено:')
            ->expectsOutputToContain('[102] Команд загружено: 1')
            ->expectsOutputToContain('Ботов обновлено: 1')
            ->assertFailed();

        $fake->assertSentCount(2);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::SECOND
            && $request->method === 'PATCH'
            && $request->path === '/me/commands'
            && $request->body === ['commands' => [['name' => 'help', 'description' => 'Помощь']]]);
    }

    public function testCommandsSyncInformsWhenNoBotsAreConfigured(): void
    {
        $this->setBots([]);
        $fake = Max::fake();

        foreach ([[], ['--all' => true]] as $parameters) {
            try {
                $this->command('max:commands:sync', $parameters)->run();
                self::fail('Ожидалась консольная ошибка при отсутствии ботов.');
            } catch (ConsoleRuntimeException $exception) {
                self::assertSame('Нет ботов с настроенным токеном.', $exception->getMessage());
            }
        }

        $fake->assertNothingSent();
    }

    public function testCommandsSyncPromptsOnlyWithBotsHavingTokens(): void
    {
        $this->setBots([
            self::MAIN => ['token' => null],
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $fake = Max::fake();

        $this
            ->command('max:commands:sync')
            ->expectsChoice('Выберите бота', '102', [101 => '101', 102 => '102'])
            ->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::SECOND);
    }

    public function testCommandsSyncReportsErrorAndContinuesSending(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(
                static fn(RecordedRequest $request): array
                    => self::botInfo($request->botId) + [
                        'commands' => [
                            [
                                'name' => 'start',
                                'description' => 'Начать',
                            ],
                        ],
                    ],
            ),
            'PATCH /me/commands' => FakeResponse::fromCallback(static function (RecordedRequest $request): array {
                if ($request->botId === self::FIRST) {
                    throw new TypeError('Invalid API response type.');
                }

                return ['success' => true];
            }),
        ]);

        $this
            ->command('max:commands:sync', ['--all' => true])
            ->expectsOutputToContain('[101] Invalid API response type.')
            ->expectsOutputToContain('[102] Список команд очищен')
            ->expectsOutputToContain('Ботов обновлено: 1')
            ->assertFailed();

        $fake->assertSentCount(4);
    }

    public function testCommandsSyncReportsReadErrorWithoutUpdatingCommands(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать']);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromCallback(static function (): never {
                throw new RuntimeException('Cannot read commands.');
            }),
        ]);

        $this
            ->command('max:commands:sync')
            ->expectsOutputToContain('[100] Cannot read commands.')
            ->expectsOutputToContain('Ботов обновлено: 0')
            ->assertFailed();

        $fake->assertNotSent('PATCH /me/commands');
    }

    public function testCommandsSyncSelectsOnlyBotHavingToken(): void
    {
        $this->setBots([
            self::FIRST => ['token' => null],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake();

        $this->command('max:commands:sync')->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::SECOND);
    }

    public function testCommandsSyncSendsConfiguredCommands(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать', 'help' => 'Помощь']);
        $fake = Max::fake();

        $this->command('max:commands:sync')->assertSuccessful();

        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'PATCH'
            && $request->path === '/me/commands'
            && $request->body === ['commands' => [
                ['name' => 'start', 'description' => 'Начать'],
                ['name' => 'help', 'description' => 'Помощь'],
            ]]);
    }

    public function testCommandsSyncSkipsAlreadyEmptyCommands(): void
    {
        $fake = Max::fake();

        $this
            ->command('max:commands:sync')
            ->doesntExpectOutputToContain('Список команд очищен')
            ->expectsOutputToContain('Ботов обновлено: 0')
            ->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertNotSent('PATCH /me/commands');
    }

    public function testCommandsSyncSkipsBotsWithoutTokensWithAll(): void
    {
        $this->setBots([
            self::FIRST => ['token' => null],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake();

        $this->command('max:commands:sync', ['--all' => true])->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::SECOND);
    }

    public function testCommandsSyncSkipsMatchingCommands(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать', 'help' => '', 'about' => null]);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'commands' => [
                    ['name' => 'start', 'description' => 'Начать'],
                    ['name' => 'help'],
                    ['name' => 'about'],
                ],
            ]),
        ]);

        $this
            ->command('max:commands:sync')
            ->doesntExpectOutputToContain('Команд загружено:')
            ->expectsOutputToContain('Ботов обновлено: 0')
            ->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertNotSent('PATCH /me/commands');
    }

    public function testCommandsSyncUpdatesCommandsInDifferentOrder(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать', 'help' => 'Помощь']);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'commands' => [
                    ['name' => 'help', 'description' => 'Помощь'],
                    ['name' => 'start', 'description' => 'Начать'],
                ],
            ]),
        ]);

        $this
            ->command('max:commands:sync')
            ->expectsOutputToContain('[100] Команд загружено: 2')
            ->expectsOutputToContain('Ботов обновлено: 1')
            ->assertSuccessful();

        $fake->assertSentCount(2);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'PATCH'
            && $request->path === '/me/commands'
            && $request->body === [
                'commands' => [
                    ['name' => 'start', 'description' => 'Начать'],
                    ['name' => 'help', 'description' => 'Помощь'],
                ],
            ]);
    }

    public function testDebugPrintsUpdatesAndUsesNextMarker(): void
    {
        $update = self::messageCreated('debug');
        $requests = 0;
        $fake = Max::fake([
            'GET /updates' => FakeResponse::fromCallback(
                static function (RecordedRequest $_request) use (&$requests, $update): array {
                    if (++$requests === 2) {
                        throw new RuntimeException('Stop debug test.');
                    }

                    return ['updates' => [$update], 'marker' => 10];
                },
            ),
        ]);

        try {
            $this
                ->command('max:debug')
                ->expectsOutputToContain('message_created')
                ->expectsOutputToContain('"text": "debug"')
                ->run();
            self::fail('The debug loop did not reach the second request.');
        } catch (RuntimeException $exception) {
            self::assertSame('Stop debug test.', $exception->getMessage());
        }

        $fake->assertSentCount(3);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->path === '/updates' && ($request->query['marker'] ?? null) === '10');
    }

    public function testInvalidBotArgumentIsRejected(): void
    {
        Max::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->command('max:me', ['bot' => 'main'])->run();
    }

    public function testMeCommandAcceptsTokenOfSameBot(): void
    {
        Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN))]);

        $this->command('max:me', ['bot' => '100'])->assertSuccessful();
    }

    public function testMeCommandAllIncludesBotsWithoutTokens(): void
    {
        $this->setBots([
            self::FIRST => ['token' => null, 'name' => 'Без токена'],
            self::SECOND => ['token' => 'token-2', 'name' => 'С токеном'],
        ]);
        $fake = Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(self::SECOND))]);

        $this
            ->command('max:me', ['--all' => true])
            ->expectsOutputToContain('[101 — Без токена]')
            ->expectsOutputToContain('[102 — С токеном]')
            ->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::SECOND);
    }

    public function testMeCommandDoesNotRepeatMatchingServerCommands(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать']);
        Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'commands' => [['name' => 'start', 'description' => 'Начать']],
            ]),
        ]);

        $this
            ->command('max:me')
            ->expectsOutputToContain('Команды на сервере совпадают с настройками.')
            ->doesntExpectOutputToContain('WARN')
            ->assertSuccessful();
    }

    public function testMeCommandIgnoresMissingDescriptions(): void
    {
        $this->config()->set('max-bot.commands', ['start' => 'Начать', 'help' => '', 'about' => null, 'empty' => null]);
        Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'commands' => [
                    ['name' => 'start', 'description' => 'Начать'],
                    ['name' => 'help'],
                    ['name' => 'about'],
                    ['name' => 'empty'],
                ],
            ]),
        ]);

        $this
            ->command('max:me')
            ->expectsOutputToContain('Команды на сервере совпадают с настройками.')
            ->doesntExpectOutputToContain('WARN')
            ->assertSuccessful();
    }

    public function testMeCommandPromptsEvenWhenDefaultBotIsConfigured(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $this->config()->set('max-bot.default', self::SECOND);
        $fake = Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(self::FIRST))]);

        $this
            ->command('max:me')
            ->expectsChoice('Выберите бота', '101', [101 => '101', 102 => '102'])
            ->assertSuccessful();

        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::FIRST);
    }

    public function testMeCommandPromptsWithBotsWithoutTokens(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => null],
        ]);
        $fake = Max::fake();

        $this
            ->command('max:me')
            ->expectsChoice('Выберите бота', '102', [101 => '101', 102 => '102'])
            ->doesntExpectOutputToContain('Данные API')
            ->doesntExpectOutputToContain('the access token is empty')
            ->assertSuccessful();

        $fake->assertNothingSent();
    }

    public function testMeCommandRejectsEmptyCommandName(): void
    {
        $this->config()->set('max-bot.commands', ['' => 'Ошибка']);
        $fake = Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(999) + [
                'description' => 'Описание бота',
                'commands' => [['name' => 'help', 'description' => 'Помощь']],
            ]),
        ]);

        $this
            ->command('max:me')
            ->expectsOutputToContain('ERROR  Имя команды не может быть пустым.')
            ->expectsOutputToContain('Описание бота')
            ->doesntExpectOutputToContain('Команды на сервере')
            ->expectsOutputToContain('Токен принадлежит другому боту')
            ->doesntExpectOutputToContain('Команды на сервере совпадают с настройками.')
            ->assertFailed();

        $fake->assertSentCount(1);
    }

    public function testMeCommandReportsConfiguredDetailsAndDifferentServerCommands(): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main', 'secret' => self::SECRET, 'params' => false]]);
        $this->config()->set('max-bot.handlers', [stdClass::class, EchoHandler::class]);
        $this->config()->set('max-bot.commands', ['start' => 'Начать']);
        EchoHandler::reset();
        Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'description' => 'Описание бота',
                'avatar_url' => 'https://example.com/avatar.jpg',
                'full_avatar_url' => 'https://example.com/full.jpg',
                'commands' => [['name' => 'help', 'description' => 'Помощь']],
            ]),
        ]);

        $this
            ->command('max:me')
            ->expectsTable(['Настройка', 'Значение'], [
                ['ID бота', '100'],
                ['Имя бота', ''],
                ['Токен задан', 'да'],
                ['Секретное слово', '***word'],
                ['Адрес Webhook', 'https://example.com/max/webhook/100'],
                ['Параметры заданы', 'да'],
                ['Подписчики', stdClass::class],
                ['Конфигураторы', EchoHandler::class],
            ], tableStyle: 'box')
            ->expectsTable(['Команда', 'Описание'], [['start', 'Начать']], tableStyle: 'box')
            ->expectsOutputToContain('Описание бота')
            ->expectsOutputToContain('https://example.com/avatar.jpg')
            ->expectsOutputToContain('https://example.com/full.jpg')
            ->expectsOutputToContain('Команды отличаются')
            ->expectsOutputToContain('Команды на сервере')
            ->expectsTable(['Команда', 'Описание'], [['help', 'Помощь']], tableStyle: 'box')
            ->doesntExpectOutputToContain(self::SECRET)
            ->doesntExpectOutputToContain('token-main')
            ->assertSuccessful();

        self::assertSame([], EchoHandler::configured());
    }

    public function testMeCommandReportsIncorrectCommandOrder(): void
    {
        $this->config()->set('max-bot.commands', ['help' => 'Помощь', 'start' => 'Начать']);
        Max::fake([
            'GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN) + [
                'commands' => [
                    ['name' => 'start', 'description' => 'Начать'],
                    ['name' => 'help', 'description' => 'Помощь'],
                ],
            ]),
        ]);

        $this
            ->command('max:me')
            ->expectsTable(
                ['Команда', 'Описание'],
                [['help', 'Помощь'], ['start', 'Начать']],
                tableStyle: 'box',
            )
            ->expectsOutputToContain('Некорректный порядок команд')
            ->expectsTable(
                ['Команда', 'Описание'],
                [['start', 'Начать'], ['help', 'Помощь']],
                tableStyle: 'box',
            )
            ->assertSuccessful();
    }

    public function testMeCommandReportsTokenOfAnotherBot(): void
    {
        Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(999))]);

        $this->command('max:me')->assertFailed();
    }

    public function testMeCommandRespectsEmptyBotOverridesAndMissingSecret(): void
    {
        $this->config()->set('max-bot.handlers', [EchoHandler::class]);
        $this->config()->set('max-bot.commands', ['start' => 'Начать']);
        $this->setBots([self::MAIN => ['token' => 'token-main', 'handlers' => [], 'commands' => []]]);
        Max::fake(['GET /me' => FakeResponse::fromArray(self::botInfo(self::MAIN))]);

        $this
            ->command('max:me')
            ->expectsTable(['Настройка', 'Значение'], [
                ['ID бота', '100'],
                ['Имя бота', ''],
                ['Токен задан', 'да'],
                ['Секретное слово', 'нет'],
                ['Адрес Webhook', ''],
                ['Параметры заданы', 'нет'],
                ['Подписчики', 'нет'],
                ['Конфигураторы', 'нет'],
            ], tableStyle: 'box')
            ->expectsOutputToContain('Команд нет.')
            ->doesntExpectOutputToContain('Начать')
            ->assertSuccessful();
    }

    public function testPollConfiguresBotWhenProcessingUpdates(): void
    {
        EchoHandler::reset();
        $this->setBots([
            self::MAIN => ['token' => 'token-main', 'secret' => self::SECRET, 'handlers' => [EchoHandler::class]],
        ]);
        $fake = Max::fake();
        $this->pollUpdates($fake, FakeResponse::fromCallback(static function (): array {
            self::assertSame([], EchoHandler::configured());

            return ['updates' => [self::messageCreated('hi')], 'marker' => 10];
        }));

        $fake->assertSent('GET /updates');
        self::assertSame([self::MAIN], EchoHandler::configured());
    }

    public function testPollContinuesAfterExceptionRenderingFails(): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        $failure = new RetryableTestException('Handler failed.');
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::identicalTo($failure));
        $this->application()->instance(ExceptionHandler::class, $exceptions);

        $processed = 0;
        Event::listen(UpdateReceived::class, static function () use (&$processed, $failure): void {
            if (++$processed === 1) {
                throw $failure;
            }
        });

        $output = new class extends BufferedOutput {
            private bool $failed = false;

            public function failed(): bool
            {
                return $this->failed;
            }

            protected function doWrite(string $message, bool $newline): void
            {
                if (str_contains($message, 'Handler failed.')) {
                    $this->failed = true;

                    throw new RuntimeException('Rendering failed.');
                }

                parent::doWrite($message, $newline);
            }
        };
        $text = $this->pollUpdates(Max::fake(), [
            self::messageCreated('first'),
            self::messageCreated('second'),
        ], output: $output);

        self::assertTrue($output->failed());
        self::assertSame(2, $processed);
        self::assertStringContainsString('HTTP 503', $text);
        self::assertStringContainsString('HTTP 200', $text);
    }

    public function testPollContinuesAfterExceptionReportingFails(): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        $failure = new RetryableTestException('Handler failed.');
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions
            ->expects(self::once())->method('report')->with(self::identicalTo($failure))
            ->willThrowException(new RuntimeException('Reporting failed.'));
        $this->application()->instance(ExceptionHandler::class, $exceptions);

        $processed = 0;
        Event::listen(UpdateReceived::class, static function () use (&$processed, $failure): void {
            if (++$processed === 1) {
                throw $failure;
            }
        });

        $text = $this->pollUpdates(Max::fake(), [self::messageCreated('first'), self::messageCreated('second')]);

        self::assertSame(2, $processed);
        self::assertStringContainsString('Handler failed.', $text);
        self::assertStringContainsString('HTTP 503', $text);
        self::assertStringContainsString('HTTP 200', $text);
    }

    public function testPollDispatchesUpdatesThroughSamePath(): void
    {
        Bus::fake();
        $this->config()->set('max-bot.queue.enabled', true);
        $update = self::messageCreated('hi');
        $fake = Max::fake();

        $this->pollUpdates($fake, [$update], ['--timeout' => 0]);

        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->path === '/updates' && $request->query['timeout'] === '0');
        Bus::assertDispatched(ProcessUpdate::class, static fn(ProcessUpdate $job): bool => $job->data === $update);
    }

    public function testPollDoesNotRetryQueueDispatchFailure(): void
    {
        $this->config()->set('max-bot.queue.enabled', true);
        $this->config()->set('max-bot.queue.connection', 'redis');
        $first = self::messageCreated('first');
        $second = self::messageCreated('second');
        $third = self::messageCreated('third');
        $attempts = [];
        $bus = $this->createMock(BusDispatcher::class);
        $bus->expects(self::exactly(3))->method('dispatch')->willReturnCallback(
            static function (ProcessUpdate $job) use (&$attempts): void {
                $attempts[] = $job->data;
                if (count($attempts) === 2) {
                    throw new RuntimeException('Queue unavailable.');
                }
            },
        );
        $this->application()->instance(BusDispatcher::class, $bus);

        $fake = Max::fake();
        $text = $this->pollUpdates($fake, [$first, $second, $third]);

        self::assertSame([$first, $second, $third], $attempts);
        self::assertStringContainsString('Queue unavailable.', $text);
        self::assertStringContainsString('HTTP 500', $text);
        $fake->assertSentCount(3);
    }

    public function testPollIgnoresInvalidHandlersWhenNoUpdates(): void
    {
        $this->config()->set('max-bot.handlers', ['gweafsdfasdrf']);
        $fake = Max::fake();

        $this->pollUpdates($fake);

        $fake->assertSent('GET /updates');
    }

    public function testPollRefusesWhenWebhookIsActive(): void
    {
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://example.com/max/webhook/100', 'time' => 0],
                ],
            ]),
        ]);

        try {
            $this->command('max:poll')->run();
            self::fail('Long Polling started with an active Webhook.');
        } catch (ConsoleRuntimeException $exception) {
            self::assertStringContainsString('Long Polling не работает.', $exception->getMessage());
        }

        $fake->assertSentCount(1);
        $fake->assertNotSent('GET /updates');
    }

    public function testPollReportsConsoleException(): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        Event::listen(UpdateReceived::class, static function (): never {
            throw new ConsoleRuntimeException('Handler failed.', 422);
        });
        $text = $this->pollUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString('Handler failed.', $text);
        $this->postJson('/max/webhook/100', self::messageCreated('hi'), [
            'X-Max-Bot-Api-Secret' => self::SECRET,
        ])->assertStatus(500);
        self::assertMatchesRegularExpression('/Завершено за \d+\.\d{3} с \| HTTP 500/', $text);
    }

    public function testPollReportsFailedProcessingTime(): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        Event::listen(UpdateReceived::class, static function (): never {
            throw new RuntimeException('Handler failed.');
        });
        $text = $this->pollUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString('Handler failed.', $text);
        $this->postJson('/max/webhook/100', self::messageCreated('hi'), [
            'X-Max-Bot-Api-Secret' => self::SECRET,
        ])->assertStatus(500);
        self::assertMatchesRegularExpression('/Завершено за \d+\.\d{3} с \| HTTP 500/', $text);
    }

    public function testPollReportsHttpException(): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        Event::listen(UpdateReceived::class, static function (): never {
            throw new HttpException(403, 'Forbidden.');
        });
        $text = $this->pollUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString('Forbidden.', $text);
        $this->postJson('/max/webhook/100', self::messageCreated('hi'), [
            'X-Max-Bot-Api-Secret' => self::SECRET,
        ])->assertStatus(500);
        self::assertMatchesRegularExpression('/Завершено за \d+\.\d{3} с \| HTTP 500/', $text);
    }

    public function testPollReportsProcessingTime(): void
    {
        $text = $this->pollUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertMatchesRegularExpression('/\d{2}:\d{2}:\d{2} message_created/', $text);
        self::assertMatchesRegularExpression('/Завершено за \d+\.\d{3} с \| HTTP 200/', $text);
    }

    #[DataProvider('processingExceptions')]
    public function testPollReportsStatusForProcessingErrors(Throwable $exception, int $status): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        Event::listen(UpdateReceived::class, static function () use ($exception): never {
            throw $exception;
        });
        $text = $this->pollUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString($exception->getMessage(), $text);
        $this->postJson('/max/webhook/100', self::messageCreated('hi'), [
            'X-Max-Bot-Api-Secret' => self::SECRET,
        ])->assertStatus($status);
        self::assertMatchesRegularExpression('/Завершено за \d+\.\d{3} с \| HTTP ' . $status . '/', $text);
    }

    public function testPollReportsTemporaryFailure(): void
    {
        $this->config()->set('max-bot.suppress_exceptions', []);
        $exception = new RetryableTestException('Try again later.');
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with($exception);
        $this->application()->instance(ExceptionHandler::class, $exceptions);
        Event::listen(UpdateReceived::class, static function () use ($exception): never {
            throw $exception;
        });

        $text = $this->pollUpdates(Max::fake(), [self::messageCreated('hi')]);

        self::assertStringContainsString('Try again later.', $text);
        self::assertStringContainsString('HTTP 503', $text);
    }

    /**
     * @param array<UpdateType|string>|null $global
     * @param array<UpdateType|string>|null $types
     * @param string[]|null $expected
     */
    #[DataProvider('updateTypes')]
    public function testPollResolvesUpdateTypes(
        ?array $global,
        ?array $types,
        ?array $expected,
    ): void {
        $this->config()->set('max-bot.types', $global);
        $this->setBots([self::MAIN => ['token' => 'token-main', 'types' => $types]]);
        $fake = Max::fake();

        $this->pollUpdates($fake);

        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->path === '/updates'
            && ($request->query['types'] ?? null) === ($expected === null ? null : implode(',', $expected)));
    }

    public function testSelectedBotWithoutTokenIsRejected(): void
    {
        $this->setBots([self::MAIN => ['token' => null]]);

        $this->expectException(ConsoleRuntimeException::class);
        $this->expectExceptionMessage('Токен у бота не настроен.');

        $this->command('max:poll', ['bot' => (string) self::MAIN])->run();
    }

    public function testWebhookDeleteExitsWithoutDeletion(): void
    {
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://a.example/hook', 'time' => 0],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:delete', ['bot' => '100'])
            ->expectsQuestion('Выберите подписку для удаления', 'exit')
            ->assertSuccessful();

        $fake->assertSentCount(1);
    }

    public function testWebhookDeletePromptsForBot(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1'],
            self::SECOND => ['token' => 'token-2'],
        ]);
        $fake = Max::fake();

        $this
            ->command('max:webhook:delete')
            ->expectsChoice('Выберите бота', '102', [101 => '101', 102 => '102'])
            ->expectsOutputToContain('✅ Подписок нет.')
            ->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool => $request->botId === self::SECOND);
    }

    public function testWebhookDeleteRemovesSubscriptions(): void
    {
        $remaining = [
            ['url' => 'https://a.example/hook', 'time' => 0],
            ['url' => 'https://b.example/hook', 'time' => 0],
        ];
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromCallback(static function () use (&$remaining): array {
                return ['subscriptions' => $remaining];
            }),
            'DELETE /subscriptions' => FakeResponse::fromCallback(static function () use (&$remaining): array {
                array_shift($remaining);

                return ['success' => true];
            }),
        ]);

        $this
            ->command('max:webhook:delete', ['bot' => '100'])
            ->expectsQuestion('Выберите подписку для удаления', 'https://a.example/hook')
            ->expectsConfirmation('Удалить подписку https://a.example/hook?', 'yes')
            ->expectsQuestion('Выберите подписку для удаления', 'https://b.example/hook')
            ->expectsConfirmation('Удалить подписку https://b.example/hook?', 'yes')
            ->expectsOutputToContain('✅ Подписок нет.')
            ->assertSuccessful();

        $fake->assertSentCount(5);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'DELETE' && $request->query['url'] === 'https://a.example/hook');
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'DELETE' && $request->query['url'] === 'https://b.example/hook');
    }

    public function testWebhookDeleteReturnsToListAfterRefusingConfirmation(): void
    {
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://a.example/hook', 'time' => 0],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:delete', ['bot' => '100'])
            ->expectsQuestion('Выберите подписку для удаления', 'https://a.example/hook')
            ->expectsConfirmation('Удалить подписку https://a.example/hook?', 'no')
            ->expectsQuestion('Выберите подписку для удаления', 'exit')
            ->assertSuccessful();

        $fake->assertSentCount(2);
    }

    public function testWebhookListContinuesAfterInvalidToken(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'invalid-token', 'name' => 'Ошибка'],
            self::SECOND => ['token' => 'token-2', 'name' => 'Рабочий'],
        ]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromCallback(
                static function (RecordedRequest $request): array|HttpResponseInterface {
                    if ($request->botId === self::FIRST) {
                        return MaxFake::createJsonResponse(
                            ['code' => 'verify.token', 'message' => 'Invalid access_token'],
                            401,
                        );
                    }

                    return ['subscriptions' => [['url' => 'https://example.com/hook', 'time' => 0]]];
                },
            ),
        ]);

        $this
            ->command('max:webhook:list', ['--all' => true])
            ->expectsOutputToContain('Подписки ботов МАКС на Webhook')
            ->expectsOutputToContain('ERROR  Invalid access_token')
            ->expectsOutputToContain('[101 — Ошибка]')
            ->expectsOutputToContain('[102 — Рабочий]')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Адрес', 'Типы событий', 'Создана'],
                [['102', 'Рабочий', 'https://example.com/hook', 'все', '1970-01-01 00:00:00']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    public function testWebhookListInformsAboutBotsWithoutSubscriptionsAfterInvalidToken(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'invalid-token', 'name' => 'Ошибка'],
            self::SECOND => ['token' => 'token-2', 'name' => 'Без подписок'],
        ]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromCallback(
                static function (RecordedRequest $request): array|HttpResponseInterface {
                    if ($request->botId === self::FIRST) {
                        return MaxFake::createJsonResponse(
                            ['code' => 'verify.token', 'message' => 'Invalid access_token'],
                            401,
                        );
                    }

                    return ['subscriptions' => []];
                },
            ),
        ]);

        $this
            ->command('max:webhook:list', ['--all' => true])
            ->expectsOutputToContain('Подписки ботов МАКС на Webhook')
            ->expectsOutputToContain('ERROR  Invalid access_token')
            ->expectsOutputToContain('[101 — Ошибка]')
            ->expectsOutputToContain('Подписок нет.')
            ->expectsOutputToContain('[102 — Без подписок]')
            ->doesntExpectOutputToContain('[102 — Без подписок] Подписок нет.')
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    public function testWebhookListInformsWhenNoSubscriptionsExist(): void
    {
        Max::fake();

        $this
            ->command('max:webhook:list')
            ->expectsOutputToContain('Подписки ботов МАКС на Webhook')
            ->expectsOutputToContain('Подписок нет.')
            ->expectsOutputToContain('[100]')
            ->doesntExpectOutputToContain('[100] Подписок нет.')
            ->assertSuccessful();
    }

    public function testWebhookListReportsInvalidTokenWithoutClaimingNoSubscriptions(): void
    {
        Max::fake([
            'GET /subscriptions' => FakeResponse::fromResponse(MaxFake::createJsonResponse(
                ['code' => 'verify.token', 'message' => 'Invalid access_token'],
                401,
            )),
        ]);

        $this
            ->command('max:webhook:list', ['bot' => '100'])
            ->expectsOutputToContain('[100]')
            ->expectsOutputToContain('ERROR  Invalid access_token')
            ->doesntExpectOutputToContain('Подписок нет.')
            ->assertFailed();
    }

    /**
     * @param list<string>|null $types
     * @param list<string>|null $serverTypes
     * @param list<string>|null $expectedTypes
     */
    #[DataProvider('subscriptionTypes')]
    public function testWebhookSyncAlwaysRefreshesExistingSubscription(
        ?array $types,
        ?array $serverTypes,
        ?array $expectedTypes,
    ): void {
        $this->setBots([
            self::MAIN => [
                'token' => 'token-main',
                'secret' => self::SECRET,
                'types' => $types,
            ],
        ]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    [
                        'url' => 'https://example.com/max/webhook/100',
                        'time' => 0,
                        'update_types' => $serverTypes,
                    ],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:sync')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['100', '', '🔄 Подписка обновлена']],
                tableStyle: 'box',
            )
            ->assertSuccessful();

        $fake->assertSentCount(2);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'POST'
            && $request->path === '/subscriptions'
            && $request->body !== null
            && $request->body['secret'] === self::SECRET
            && ($expectedTypes === null
                ? !array_key_exists('update_types', $request->body)
                : ($request->body['update_types'] ?? null) === $expectedTypes));
    }

    public function testWebhookSyncCancelsWhenDisabledWithoutConfirmation(): void
    {
        $this->config()->set('max-bot.webhook.enabled', false);
        $fake = Max::fake();

        $this
            ->command('max:webhook:sync')
            ->expectsConfirmation(
                'Webhook отключён. Будут удалены подписки выбранных ботов на настроенные для них URL. Продолжить?',
                'no',
            )
            ->expectsOutputToContain('⏹️ Синхронизация отменена.')
            ->assertSuccessful();

        $fake->assertNothingSent();
    }

    public function testWebhookSyncChecksBotWithoutSecret(): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main']]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://other.example/hook', 'time' => 0],
                    ['url' => 'https://example.com/max/webhook/1000', 'time' => 0],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:sync')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['100', '', '✅ Подписка отсутствует']],
                tableStyle: 'box',
            )
            ->assertSuccessful();

        $fake->assertSentCount(1);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'GET' && $request->path === '/subscriptions');
    }

    public function testWebhookSyncContinuesAfterApiErrorAndSkipsBotsWithoutToken(): void
    {
        $this->setBots([
            self::MAIN => ['name' => 'Без токена'],
            self::FIRST => ['token' => 'invalid-token'],
            self::SECOND => ['token' => 'token-2', 'secret' => self::SECRET],
        ]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromCallback(
                static function (RecordedRequest $request): array|HttpResponseInterface {
                    if ($request->botId === self::FIRST) {
                        return MaxFake::createJsonResponse(
                            ['code' => 'verify.token', 'message' => 'Invalid access_token'],
                            401,
                        );
                    }

                    return ['subscriptions' => []];
                },
            ),
        ]);

        $this
            ->command('max:webhook:sync', ['--all' => true])
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['101', '', '❌ Ошибка получения данных: Invalid access_token'], ['102', '', '🟢 Подписка добавлена']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(3);
    }

    public function testWebhookSyncDeletesSubscriptionsWhenDisabledAfterConfirmation(): void
    {
        $this->config()->set('max-bot.webhook.enabled', false);
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'secret' => self::SECRET],
            self::SECOND => ['token' => 'token-2', 'secret' => self::SECRET],
        ]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://example.com/max/webhook/101', 'time' => 0],
                    ['url' => 'https://example.com/max/webhook/102', 'time' => 0],
                    ['url' => 'https://old.example/hook', 'time' => 0],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:sync', ['--all' => true])
            ->expectsConfirmation(
                'Webhook отключён. Будут удалены подписки выбранных ботов на настроенные для них URL. Продолжить?',
                'yes',
            )
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['101', '', '🔴 Подписка удалена'], ['102', '', '🔴 Подписка удалена']],
                tableStyle: 'box',
            )
            ->assertSuccessful();

        $fake->assertSentCount(4);
        foreach ([self::FIRST, self::SECOND] as $botId) {
            $fake->assertSent(static fn(RecordedRequest $request): bool
                => $request->botId === $botId
                && $request->method === 'DELETE'
                && $request->query['url'] === 'https://example.com/max/webhook/' . $botId);
        }
    }

    public function testWebhookSyncRejectsGlobalTrueTypes(): void
    {
        $this->config()->set('max-bot.types', true);
        $fake = Max::fake();

        $this
            ->command('max:webhook:sync')
            ->expectsOutputToContain('❌ Ошибка добавления подписки: max-bot.types must be an array or null.')
            ->assertFailed();

        $fake->assertSentCount(1);
    }

    public function testWebhookSyncRejectsHttpBeforeSendingRequests(): void
    {
        $this->config()->set('max-bot.webhook.enabled', false);
        $this->config()->set('max-bot.webhook.url', 'http://localhost/max/webhook');
        $fake = Max::fake();

        $this
            ->command('max:webhook:sync')
            ->expectsOutputToContain('http://localhost/max/webhook/')
            ->expectsOutputToContain('❌ Адрес Webhook должен использовать протокол https.')
            ->assertFailed();

        $fake->assertNothingSent();
    }

    public function testWebhookSyncRemovesOwnSubscriptionWithoutSecret(): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main']]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://example.com/max/webhook/100', 'time' => 0],
                    ['url' => 'https://old.example/hook', 'time' => 0],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:sync')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['100', '', '🔴 Подписка удалена']],
                tableStyle: 'box',
            )
            ->assertSuccessful();

        $fake->assertSentCount(2);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'DELETE' && $request->query['url'] === 'https://example.com/max/webhook/100');
    }

    public function testWebhookSyncReportsDeletionError(): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main']]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://example.com/max/webhook/100', 'time' => 0],
                ],
            ]),
            'DELETE /subscriptions' => FakeResponse::fromArray(['success' => false, 'message' => 'Deletion rejected']),
        ]);

        $this
            ->command('max:webhook:sync')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['100', '', '❌ Ошибка удаления подписки: Deletion rejected']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    public function testWebhookSyncReportsInvalidSecretAsUpdateError(): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main', 'secret' => '1234']]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://example.com/max/webhook/100', 'time' => 0],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:sync')
            ->expectsOutputToContain('❌ Ошибка обновления подписки: Argument "secret"')
            ->assertFailed();

        $fake->assertSentCount(1);
    }

    public function testWebhookSyncReportsRejectedSubscription(): void
    {
        $fake = Max::fake([
            'POST /subscriptions' => FakeResponse::fromArray(
                ['success' => false, 'message' => 'Subscription rejected'],
            ),
        ]);

        $this
            ->command('max:webhook:sync')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['100', '', '❌ Ошибка добавления подписки: Subscription rejected']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    /**
     * @param array<UpdateType|string>|null $global
     * @param array<UpdateType|string>|null $types
     * @param string[]|null $expected
     */
    #[DataProvider('updateTypes')]
    public function testWebhookSyncResolvesUpdateTypes(
        ?array $global,
        ?array $types,
        ?array $expected,
    ): void {
        $this->config()->set('max-bot.types', $global);
        $this->setBots([self::MAIN => ['token' => 'token-main', 'secret' => self::SECRET, 'types' => $types]]);
        $fake = Max::fake();

        $this->command('max:webhook:sync')->assertSuccessful();

        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'POST'
            && $request->path === '/subscriptions'
            && ($request->body['update_types'] ?? null) === $expected);
    }

    public function testWebhookSyncSelectsBotByIdAndAddsMissingUrl(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'secret' => self::SECRET],
            self::SECOND => ['token' => 'token-2', 'secret' => self::SECRET],
        ]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => 'https://other.example/hook', 'time' => 0],
                ],
            ]),
        ]);

        $this->command('max:webhook:sync', ['bot' => '101'])->assertSuccessful();

        $fake->assertSentCount(2);
        $fake->assertWebhookSet('https://example.com/max/webhook/101', self::FIRST);
    }

    public function testWebhookSyncSubscribesAllBots(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'secret' => 'secret_first', 'types' => ['message_created']],
            self::SECOND => ['token' => 'token-2', 'secret' => 'secret_second', 'types' => ['message_callback']],
        ]);
        $fake = Max::fake();

        $this
            ->command('max:webhook:sync', ['--all' => true])
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['101', '', '🟢 Подписка добавлена'], ['102', '', '🟢 Подписка добавлена']],
                tableStyle: 'box',
            )
            ->assertSuccessful();

        $fake->assertWebhookSet('https://example.com/max/webhook/101', self::FIRST);
        $fake->assertWebhookSet('https://example.com/max/webhook/102', self::SECOND);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->path === '/subscriptions'
            && ($request->body['secret'] ?? null) === 'secret_first'
            && ($request->body['update_types'] ?? null) === ['message_created']);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::SECOND && ($request->body['update_types'] ?? null) === ['message_callback']);
    }

    public function testWebhookSyncUpdatesOutdatedEvents(): void
    {
        $this->setBots([
            self::MAIN => [
                'token' => 'token-main',
                'secret' => self::SECRET,
                'types' => ['message_callback'],
            ],
        ]);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    [
                        'url' => 'https://example.com/max/webhook/100',
                        'time' => 0,
                        'update_types' => ['message_created'],
                    ],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:sync')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Статус'],
                [['100', '', '🔄 Подписка обновлена']],
                tableStyle: 'box',
            )
            ->assertSuccessful();

        $fake->assertSentCount(2);
        $fake->assertSent(static fn(RecordedRequest $request): bool
            => $request->method === 'POST'
            && $request->body !== null
            && $request->body['update_types'] === ['message_callback']
            && $request->body['secret'] === self::SECRET);
    }

    /**
     * @return iterable<string, array{array<UpdateType|string>|null, array<UpdateType|string>|null, string[]|null}>
     */
    public static function updateTypes(): iterable
    {
        $all = array_column(UpdateType::cases(), 'value');

        yield 'global' => [['message_created'], null, ['message_created']];
        yield 'bot' => [['message_created'], ['message_callback'], ['message_callback']];
        yield 'global enum' => [[UpdateType::MessageCreated], null, ['message_created']];
        yield 'bot enum' => [null, [UpdateType::MessageCallback], ['message_callback']];
        yield 'mixed types' => [
            null,
            [UpdateType::MessageCreated, 'message_callback'],
            ['message_created', 'message_callback'],
        ];
        yield 'duplicate global types' => [
            ['message_created', UpdateType::MessageCreated, 'message_created'],
            null,
            ['message_created'],
        ];
        yield 'duplicate bot types' => [
            null,
            [UpdateType::MessageCallback, 'message_created', 'message_callback', UpdateType::MessageCreated],
            ['message_callback', 'message_created'],
        ];
        yield 'all global events' => [null, null, null];
        yield 'all explicit global events' => [$all, null, $all];
        yield 'all explicit bot events' => [null, array_reverse($all), array_reverse($all)];
        yield 'override all global events' => [null, ['message_created'], ['message_created']];
        yield 'empty global' => [[], null, null];
        yield 'empty bot' => [['message_created'], [], null];
        yield 'API default' => [null, null, null];
    }

    /**
     * @return array<string, mixed>
     */
    private static function botInfo(int $id): array
    {
        return ['user_id' => $id, 'first_name' => 'Bot', 'is_bot' => true, 'last_activity_time' => 0];
    }

    /**
     * @param list<array<string, mixed>>|FakeResponse $updates
     * @param array<string, mixed> $options
     */
    private function pollUpdates(
        MaxFake $fake,
        array|FakeResponse $updates = [],
        array $options = [],
        ?BufferedOutput $output = null,
    ): string {
        $response = $updates instanceof FakeResponse
            ? $updates
            : FakeResponse::fromArray(['updates' => $updates, 'marker' => 10]);
        $stop = new RuntimeException('Stop polling test.');
        $requests = 0;
        $fake->respond('GET /updates', FakeResponse::fromCallback(
            static function (RecordedRequest $request) use (&$requests, $response, $stop): HttpResponseInterface {
                if (++$requests === 2) {
                    self::assertSame('10', $request->query['marker'] ?? null);

                    throw $stop;
                }

                return $response->resolve($request);
            },
        ));

        $output ??= new BufferedOutput();
        try {
            Artisan::call('max:poll', $options, $output);
            self::fail('The polling loop did not reach the next request.');
        } catch (RuntimeException $exception) {
            self::assertSame($stop, $exception);
        }

        return $output->fetch();
    }
}
