<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Bot\BotRepositoryInterface;
use MaxMessenger\Laravel\Bot\DatabaseBotRepository;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Models\Bot;
use MaxMessenger\Laravel\Modules\UpdateLog\UpdateLogConfigurator;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use TypeError;
use UnexpectedValueException;

use function array_keys;
use function base64_encode;
use function json_decode;
use function sprintf;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

final class DatabaseBotRepositoryTest extends TestCase
{
    public function testApiLoadsOnlyToken(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token']);
        DB::table('max_bots')->where('id', 555)->update(['secret' => 'invalid-encrypted-value']);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $manager = $this->manager();
        $fake = $manager->fake();
        $api = $manager->api(555);

        self::assertSame($api, $manager->api(555));
        $queries = DB::getQueryLog();
        self::assertCount(1, $queries);
        self::assertStringStartsWith('select "token" from', $queries[0]['query']);
        self::assertStringContainsString('where "max_bots"."id" = ? limit 1', $queries[0]['query']);
        self::assertSame([555], $queries[0]['bindings']);
        $api->sendMessageToUser(1, 'test');
        $fake->assertSentCount(1);
    }

    public function testBotLoadsFullRowWithOneQuery(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token', 'secret' => 'db_secret']);
        Bot::query()->create(['id' => 556, 'token' => 'other-token']);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $manager = $this->manager();
        $fake = $manager->fake();
        $bot = $manager->bot(555);

        self::assertSame($bot, $manager->bot(555));
        self::assertSame($bot->getApiClient(), $manager->api(555));
        $queries = DB::getQueryLog();
        self::assertCount(1, $queries);
        self::assertStringStartsWith('select * from "max_bots"', $queries[0]['query']);
        self::assertStringContainsString('where "max_bots"."id" = ? limit 1', $queries[0]['query']);
        self::assertSame([555], $queries[0]['bindings']);
        $bot->getApiClient()->sendMessageToUser(1, 'test');
        $fake->assertSentCount(1);
    }

    public function testBotWithoutTokenCannotCreateApiClient(): void
    {
        Bot::query()->create(['id' => 555]);

        $this->expectException(BotNotFoundException::class);
        $this->expectExceptionMessage('Bot 555 is not found.');

        $this->manager()->api(555);
    }

    public function testBotsAreLoadedFromDatabase(): void
    {
        Bot::query()->create([
            'id' => 555,
            'name' => 'Shop',
            'token' => 'db-token',
            'secret' => 'db_secret',
            'handlers' => EchoHandler::class,
            'commands' => ['start' => 'Начать'],
            'types' => ' message_created | message_callback ',
        ]);

        $this->setBots([self::FIRST => ['token' => 'config-token']]);
        $repository = new DatabaseBotRepository();
        self::assertCount(1, $repository->all());
        self::assertSame($repository->all()[0], $repository->find(555));
        self::assertCount(1, $this->manager()->definitions());

        $definition = $this->manager()->definition(555);

        self::assertSame(555, $definition->id);
        self::assertSame('Shop', $definition->name);
        self::assertSame('db-token', $definition->getToken());
        self::assertSame('db_secret', $definition->getSecret());
        self::assertSame([EchoHandler::class], $definition->handlers);
        self::assertSame(['start' => 'Начать'], $definition->commands);
        self::assertSame([' message_created ', ' message_callback '], $definition->types);
        self::assertSame('https://example.com/max/webhook/555', $this->manager()->webhookUrl($definition->id));
    }

    public function testBotsWithoutTokenAreReturned(): void
    {
        $this->config()->set('max-bot.default', 557);
        $emptyToken = Bot::query()->create(['id' => 555, 'token' => ''])->fresh();
        $nullToken = Bot::query()->create(['id' => 556])->fresh();
        Bot::query()->create(['id' => 557, 'token' => 'db-token']);

        self::assertNotNull($emptyToken);
        self::assertNotNull($nullToken);
        self::assertFalse($emptyToken->toBotDefinition()->hasToken());
        self::assertFalse($nullToken->toBotDefinition()->hasToken());
        self::assertFalse($this->manager()->find(555)?->hasToken());
        self::assertFalse($this->manager()->find(556)?->hasToken());
        self::assertTrue($this->manager()->find(557)?->hasToken());
        self::assertCount(3, $this->manager()->definitions());
        self::assertSame(557, $this->manager()->definition()->id);
    }

    public function testCommandsAreStoredInOrder(): void
    {
        $commands = ['status' => 'Состояние', 'help' => null, 42 => '', 'start' => 'Начать'];
        $bot = Bot::query()->create(['id' => 555, 'commands' => $commands]);

        $stored = DB::table('max_bots')->where('id', 555)->value('commands');
        self::assertIsString($stored);
        self::assertSame([
            ['status', 'Состояние'],
            ['help'],
            [42],
            ['start', 'Начать'],
        ], json_decode($stored, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(
            ['status' => 'Состояние', 'help' => null, 42 => null, 'start' => 'Начать'],
            $bot->refresh()->commands,
        );

        $reordered = ['start' => 'Начать', 'help' => null, 42 => '', 'status' => 'Состояние'];
        $bot->update(['commands' => $reordered]);

        self::assertSame(
            ['start' => 'Начать', 'help' => null, 42 => null, 'status' => 'Состояние'],
            $this->manager()->definition(555)->commands,
        );
    }

    public function testCommandsRejectInvalidDescriptionsOnWrite(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The description for command "start" must be a string or null.');

        Bot::query()->create(['id' => 555, 'commands' => ['start' => false]]);
    }

    public function testCommandsRejectInvalidStoredEntries(): void
    {
        $cases = [
            42,
            '[',
            '{}',
            'null',
            '[null]',
            '[[]]',
            '[["", "description"]]',
            '[["  "]]',
            '[[true]]',
            '[["extra", "Text", 0]]',
            '[["wrong", false]]',
            '[["too_deep", []]]',
            '[["help"], ["help", "Updated"]]',
            '[[0], ["0"]]',
        ];
        foreach ($cases as $stored) {
            $bot = new Bot();
            $bot->setRawAttributes(['commands' => $stored]);
            try {
                $bot->commands;
                self::fail(sprintf('Invalid commands were accepted: %s', $stored));
            } catch (ConfigurationException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        $bot = new Bot();
        $bot->setRawAttributes(['commands' => '[["help"], [0, "Zero"], ["blank", "  "], ["empty", ""]]']);
        self::assertSame(['help' => null, 0 => 'Zero', 'blank' => '  ', 'empty' => null], $bot->commands);

        $bot = new Bot();
        $bot->setRawAttributes(['commands' => '[]']);
        self::assertSame([], $bot->commands);

        $bot = new Bot();
        $bot->setRawAttributes(['commands' => null]);
        self::assertNull($bot->commands);
    }

    public function testCommandsRejectInvalidTypeOnWrite(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The commands must be an array or null.');

        Bot::query()->create(['id' => 555, 'commands' => '[]']);
    }

    public function testConfigSourceDoesNotLoadDatabaseBots(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token']);
        $this->config()->set('max-bot.source', 'config');
        $this->setBots([self::FIRST => ['token' => 'config-token'], self::SECOND => ['token' => 'token-2']]);

        $definitions = $this->manager()->definitions();

        self::assertCount(2, $definitions);
        self::assertSame('config-token', $this->manager()->definition(self::FIRST)->getToken());
    }

    public function testDefinitionsAreCachedAcrossScopes(): void
    {
        $bot = Bot::query()->create(['id' => 555, 'token' => 'db-token']);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $definition = $this->manager()->find(555);
        $definitions = $this->manager()->definitions();

        self::assertNotNull($definition);
        self::assertSame([0], array_keys($definitions));
        self::assertEquals($definition, $definitions[0]);
        self::assertSame($definitions, $this->manager()->definitions());
        self::assertSame($definitions[0], $this->manager()->find(555));
        self::assertNull($this->manager()->find(999));
        self::assertCount(2, DB::getQueryLog());

        $bot->update(['token' => 'updated-token']);
        self::assertSame('db-token', $this->manager()->definition(555)->getToken());

        $this->application()->forgetScopedInstances();

        self::assertSame('db-token', $this->manager()->definition(555)->getToken());
        self::assertSame('db-token', $this->repository()->find(555)?->getToken());
    }

    public function testEmptyListIsCached(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        self::assertSame([], $this->manager()->definitions());
        self::assertSame([], $this->manager()->definitions());
        self::assertNull($this->manager()->find(555));
        self::assertNull($this->repository()->getToken(555));
        self::assertCount(1, DB::getQueryLog());
    }

    public function testFindLoadsOnlyRequestedBotAndCachesHits(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token']);
        Bot::query()->create(['id' => 556, 'token' => 'other-token']);
        Bot::query()->create(['id' => 557]);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $definition = $this->manager()->find(555);

        self::assertNotNull($definition);
        self::assertSame(555, $definition->id);
        self::assertSame($definition, $this->manager()->find(555));
        $queries = DB::getQueryLog();
        self::assertCount(1, $queries);
        self::assertStringContainsString('where', $queries[0]['query']);
        self::assertStringContainsString('limit 1', $queries[0]['query']);
        self::assertSame([555], $queries[0]['bindings']);

        self::assertNull($this->manager()->find(999));
        self::assertNull($this->manager()->find(999));
        self::assertCount(3, DB::getQueryLog());
        $withoutToken = $this->manager()->find(557);
        self::assertNotNull($withoutToken);
        self::assertFalse($withoutToken->hasToken());
        self::assertSame($withoutToken, $this->manager()->find(557));
        self::assertSame('db-token', $this->repository()->getToken(555));
        self::assertNull($this->repository()->getToken(557));
        self::assertNull($this->repository()->getToken(999));
        self::assertCount(5, DB::getQueryLog());
    }

    public function testGetTokenCachesMissingBotsAndBotsWithoutTokens(): void
    {
        Bot::query()->create(['id' => 555]);
        Bot::query()->create(['id' => 556, 'token' => '']);
        DB::enableQueryLog();
        DB::flushQueryLog();

        foreach ([555, 556, 999] as $id) {
            self::assertNull($this->repository()->getToken($id));
            self::assertNull($this->repository()->getToken($id));
        }
        self::assertCount(3, DB::getQueryLog());
    }

    public function testGetTokenDoesNotCachePartialDefinitionsAsFullDefinitions(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token', 'name' => 'Shop', 'secret' => 'db_secret']);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $token = $this->repository()->getToken(555);
        $definition = $this->manager()->find(555);

        self::assertSame('db-token', $token);
        self::assertNotNull($definition);
        self::assertSame('Shop', $definition->name);
        self::assertSame('db_secret', $definition->getSecret());
        self::assertSame($token, $this->repository()->getToken(555));
        self::assertEquals([$definition], $this->manager()->definitions());
        self::assertSame($token, $this->repository()->getToken(555));
        self::assertCount(3, DB::getQueryLog());
    }

    public function testGetTokenLoadsOnlyTokenAndCachesItAcrossScopes(): void
    {
        $bot = Bot::query()->create(['id' => 555, 'token' => 'db-token', 'name' => 'Shop']);
        DB::table('max_bots')->where('id', 555)->update(['secret' => 'invalid-encrypted-value']);
        DB::enableQueryLog();
        DB::flushQueryLog();

        self::assertSame('db-token', $this->repository()->getToken(555));
        self::assertSame('db-token', $this->repository()->getToken(555));
        $queries = DB::getQueryLog();
        self::assertCount(1, $queries);
        self::assertStringStartsWith('select "token" from', $queries[0]['query']);
        self::assertSame([555], $queries[0]['bindings']);

        $bot->update(['token' => 'updated-token']);
        self::assertSame('db-token', $this->repository()->getToken(555));

        $this->application()->forgetScopedInstances();

        self::assertSame('db-token', $this->repository()->getToken(555));

        $this->application()->forgetInstance(BotRepositoryInterface::class);

        self::assertSame('updated-token', $this->repository()->getToken(555));
    }

    public function testGetTokenUsesCachedListWithoutReusingPartialDefinitions(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token', 'name' => 'Shop']);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $token = $this->repository()->getToken(555);
        $definitions = $this->manager()->definitions();

        self::assertSame('db-token', $token);
        self::assertSame('Shop', $definitions[0]->name);
        self::assertSame($token, $this->repository()->getToken(555));
        self::assertNull($this->manager()->find(999));
        self::assertCount(2, DB::getQueryLog());
    }

    public function testHandlersAreStoredAsPipeSeparatedText(): void
    {
        $handlers = [UpdateLogConfigurator::class, EchoHandler::class];
        $text = UpdateLogConfigurator::class . '|' . EchoHandler::class;
        $bot = Bot::query()->create(['id' => 555, 'token' => 'db-token', 'handlers' => $text])->fresh();

        self::assertNotNull($bot);
        self::assertSame(
            UpdateLogConfigurator::class . '|' . EchoHandler::class,
            DB::table('max_bots')->where('id', 555)->value('handlers'),
        );
        self::assertSame($text, $bot->handlers);
        self::assertSame($handlers, $bot->toBotDefinition()->handlers);

        DB::table('max_bots')->where('id', 555)->update(['handlers' => 'first|second']);
        self::assertSame(['first', 'second'], $bot->refresh()->toBotDefinition()->handlers);
    }

    public function testHandlersRejectNonStringStorage(): void
    {
        $bot = new Bot();
        $bot->setRawAttributes(['id' => 555, 'handlers' => []]);
        $this->expectException(TypeError::class);

        $bot->toBotDefinition();
    }

    public function testNullInheritsDefaultsAndEmptyStringsOverrideLists(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token']);
        Bot::query()->create([
            'id' => 556,
            'token' => 'db-token',
            'handlers' => '',
            'commands' => [],
            'types' => '',
            'params' => '',
        ]);

        $inherited = $this->manager()->definition(555);
        $empty = $this->manager()->definition(556);

        self::assertNull($inherited->handlers);
        self::assertNull($inherited->commands);
        self::assertNull($inherited->types);
        self::assertNull($inherited->params);
        self::assertSame([], $empty->handlers);
        self::assertSame([], $empty->commands);
        self::assertSame([], $empty->types);
        self::assertSame('', $empty->params);
        self::assertNull(DB::table('max_bots')->where('id', 555)->value('handlers'));
        self::assertSame('', DB::table('max_bots')->where('id', 556)->value('handlers'));

        $this->config()->set('max-bot.handlers', [EchoHandler::class]);
        $fake = $this->manager()->fake();
        foreach ([555, 556] as $id) {
            $this->manager()->bot($id)->handleUpdate(Update::newFromData(self::messageCreated('hi')));
        }
        $fake->assertSentCount(1);
        $fake->assertMessageSent('echo: hi');
    }

    public function testParamsAreStoredAsJson(): void
    {
        foreach ([null, '', 'value', false, 0, 42, 1.5, [], ['shop_id' => 42]] as $index => $params) {
            $bot = Bot::query()->create(['id' => 1000 + $index, 'token' => 'db-token', 'params' => $params])->fresh();

            self::assertNotNull($bot);
            self::assertSame($params, $bot->params);
            self::assertSame($params, $this->manager()->definition($bot->id)->params);
            $this->application()->forgetScopedInstances();
        }
    }

    public function testTokenIsEncryptedAtRest(): void
    {
        $bot = Bot::query()->create(['id' => 555, 'token' => 'db-token', 'secret' => 'db_secret']);

        $row = DB::table('max_bots')->first();

        self::assertNotNull($row);
        self::assertNotSame('db-token', $row->token);
        self::assertNotSame('db_secret', $row->secret);

        $reloaded = $bot->fresh();
        self::assertNotNull($reloaded);
        self::assertSame(555, $reloaded->id);
        self::assertSame('db-token', $reloaded->token);
        self::assertSame('db_secret', $reloaded->secret);
        self::assertArrayNotHasKey('token', $reloaded->toArray());
        self::assertArrayNotHasKey('secret', $reloaded->toArray());
    }

    public function testWebhookAcceptsDatabaseBot(): void
    {
        Bot::query()->create(['id' => 555, 'token' => 'db-token', 'secret' => 'db_secret']);

        $this
            ->postJson('/max/webhook/555', self::messageCreated('hi'), [MaxBot::SECRET_HEADER => 'db_secret'])
            ->assertOk();
        $this
            ->postJson('/max/webhook/555', self::messageCreated('hi'), [MaxBot::SECRET_HEADER => self::SECRET])
            ->assertNotFound();
    }

    public function testWebhookRejectsBotWithoutToken(): void
    {
        Bot::query()->create(['id' => 555, 'secret' => self::SECRET]);

        $this
            ->postJson('/max/webhook/555', self::messageCreated('hi'), [MaxBot::SECRET_HEADER => self::SECRET])
            ->assertNotFound();
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        /** @var Repository $config */
        $config = $app->make('config');
        $config->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $config->set('database.default', 'testing');
        $config->set('max-bot.source', 'database');
    }

    private function repository(): BotRepositoryInterface
    {
        return $this->application()->make(BotRepositoryInterface::class);
    }
}
