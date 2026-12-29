<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\Contract\Http\HttpResponseInterface;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class WebhookCheckTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>|null, list<string>|null, list<string>|null, bool}>
     */
    public static function subscriptionTypes(): iterable
    {
        yield 'all events' => [null, null, null, true];
        yield 'different order' => [
            ['message_created', 'message_callback'],
            null,
            ['message_callback', 'message_created'],
            true,
        ];
        yield 'inherit global types' => [null, ['message_created'], ['message_created'], true];
        yield 'override global types' => [['message_callback'], ['message_created'], ['message_callback'], true];
        yield 'override with all events' => [[], ['message_created'], null, true];
        yield 'empty events' => [[], null, [], true];
        yield 'different events' => [['message_created'], null, ['message_callback'], false];
        yield 'missing event' => [['message_created', 'message_callback'], null, ['message_created'], false];
        yield 'unexpected all events' => [['message_created'], null, null, false];
        yield 'expected all events' => [null, null, ['message_created'], false];
        yield 'empty instead of all events' => [null, null, [], true];
        yield 'all instead of empty events' => [[], null, null, true];
        yield 'empty instead of configured events' => [['message_created'], null, [], false];
    }

    public function testContinuesAfterInvalidToken(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'invalid-token', 'name' => 'Ошибка'],
            self::SECOND => ['token' => 'token-2', 'name' => 'Посторонняя подписка'],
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

                    return ['subscriptions' => [['url' => 'https://other.example/hook', 'time' => 0]]];
                },
            ),
        ]);

        $this
            ->command('max:webhook:check', ['--all' => true])
            ->expectsOutputToContain('[101 — Ошибка]')
            ->expectsOutputToContain('ERROR  Invalid access_token')
            ->doesntExpectOutputToContain('[101 — Ошибка] Invalid access_token')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Адрес', 'Создана'],
                [['102', 'Посторонняя подписка', 'https://other.example/hook', '1970-01-01 00:00:00']],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(2);
    }

    public function testHidesBotsWithoutForeignSubscriptions(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'secret' => self::SECRET, 'name' => 'Правильная подписка'],
            self::SECOND => ['token' => 'token-2', 'name' => 'Без подписок'],
        ]);
        $url = $this->manager()->webhookUrl(self::FIRST);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromCallback(static fn(RecordedRequest $request): array
                => ['subscriptions' => $request->botId === self::FIRST ? [['url' => $url, 'time' => 0]] : []]),
        ]);

        $this
            ->command('max:webhook:check', ['--all' => true])
            ->doesntExpectOutputToContain('Правильная подписка')
            ->doesntExpectOutputToContain('Без подписок')
            ->doesntExpectOutputToContain($url)
            ->doesntExpectOutputToContain('Подписок нет.')
            ->doesntExpectOutputToContain('ID бота')
            ->expectsOutputToContain('Все подписки в порядке.')
            ->assertSuccessful();

        $fake->assertSentCount(2);
    }

    /**
     * @param list<string>|null $botTypes
     * @param list<string>|null $globalTypes
     * @param list<string>|null $actualTypes
     */
    #[DataProvider('subscriptionTypes')]
    public function testMatchesSubscriptionTypes(
        ?array $botTypes,
        ?array $globalTypes,
        ?array $actualTypes,
        bool $matches,
    ): void {
        $this->setBots([
            self::MAIN => [
                'token' => 'token-main',
                'secret' => self::SECRET,
                'types' => $botTypes,
            ],
        ]);
        $this->config()->set('max-bot.types', $globalTypes);
        $url = $this->manager()->webhookUrl(self::MAIN);
        Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    [
                        'url' => $url,
                        'time' => 0,
                        'update_types' => $actualTypes,
                    ],
                ],
            ]),
        ]);

        $command = $this
            ->command('max:webhook:check')
            ->expectsOutputToContain('Команда не проверяет корректность секретного слова Webhook.');
        if ($matches) {
            $command->doesntExpectOutputToContain('[100]')->assertSuccessful();
        } else {
            $command
                ->expectsOutputToContain('[100]')
                ->expectsOutputToContain('ERROR  Типы событий подписки на Webhook не соответствуют настройкам.')
                ->expectsTable(
                    ['ID бота', 'Имя бота', 'Адрес', 'Создана'],
                    [['100', '', $url, '1970-01-01 00:00:00']],
                    tableStyle: 'box',
                )
                ->assertFailed();
        }
    }

    public function testReportsMissingExpectedSubscription(): void
    {
        Max::fake();

        $this
            ->command('max:webhook:check')
            ->expectsOutputToContain('[100]')
            ->expectsOutputToContain('ERROR  Ожидаемая подписка на Webhook отсутствует.')
            ->doesntExpectOutputToContain('Все подписки в порядке.')
            ->doesntExpectOutputToContain('[100] Ожидаемая подписка на Webhook отсутствует.')
            ->assertFailed();
    }

    public function testReportsMissingExpectedSubscriptionWhenOnlyForeignSubscriptionExists(): void
    {
        Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray(
                ['subscriptions' => [['url' => 'https://other.example/hook', 'time' => 0]]],
            ),
        ]);

        $this
            ->command('max:webhook:check')
            ->expectsOutputToContain('[100]')
            ->expectsOutputToContain('ERROR  Ожидаемая подписка на Webhook отсутствует.')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Адрес', 'Создана'],
                [['100', '', 'https://other.example/hook', '1970-01-01 00:00:00']],
                tableStyle: 'box',
            )
            ->assertFailed();
    }

    public function testShowsOnlyForeignSubscriptionsForSelectedBot(): void
    {
        $this->setBots([
            self::FIRST => ['token' => 'token-1', 'secret' => self::SECRET, 'name' => 'Первый'],
            self::SECOND => ['token' => 'token-2', 'name' => 'Второй'],
        ]);
        $url = $this->manager()->webhookUrl(self::FIRST);
        $otherBotUrl = $this->manager()->webhookUrl(self::SECOND);
        $fake = Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray([
                'subscriptions' => [
                    ['url' => $url, 'time' => 0],
                    ['url' => $otherBotUrl, 'time' => 0],
                    ['url' => 'https://other.example/empty', 'update_types' => [], 'time' => 0],
                    ['url' => 'https://other.example/events', 'update_types' => ['message_created'], 'time' => 0],
                ],
            ]),
        ]);

        $this
            ->command('max:webhook:check', ['bot' => '101'])
            ->expectsOutputToContain('[101 — Первый]')
            ->doesntExpectOutputToContain($url)
            ->doesntExpectOutputToContain('[102 — Второй]')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Адрес', 'Создана'],
                [
                    ['101', 'Первый', $otherBotUrl, '1970-01-01 00:00:00'],
                    ['101', 'Первый', 'https://other.example/empty', '1970-01-01 00:00:00'],
                    ['101', 'Первый', 'https://other.example/events', '1970-01-01 00:00:00'],
                ],
                tableStyle: 'box',
            )
            ->assertFailed();

        $fake->assertSentCount(1);
    }

    public function testShowsSubscriptionWhenBotHasNoSecret(): void
    {
        $this->setBots([self::MAIN => ['token' => 'token-main']]);
        $url = $this->manager()->webhookUrl(self::MAIN);
        Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray(
                ['subscriptions' => [['url' => $url, 'time' => 0]]],
            ),
        ]);

        $this
            ->command('max:webhook:check')
            ->doesntExpectOutputToContain('Типы событий')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Адрес', 'Создана'],
                [['100', '', $url, '1970-01-01 00:00:00']],
                tableStyle: 'box',
            )
            ->assertFailed();
    }

    public function testShowsSubscriptionWhenWebhookIsDisabled(): void
    {
        $this->config()->set('max-bot.webhook.enabled', false);
        $url = $this->manager()->webhookUrl(self::MAIN);
        Max::fake([
            'GET /subscriptions' => FakeResponse::fromArray(
                ['subscriptions' => [['url' => $url, 'time' => 0]]],
            ),
        ]);

        $this
            ->command('max:webhook:check')
            ->expectsTable(
                ['ID бота', 'Имя бота', 'Адрес', 'Создана'],
                [['100', '', $url, '1970-01-01 00:00:00']],
                tableStyle: 'box',
            )
            ->assertFailed();
    }
}
