<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use MaxMessenger\Laravel\Bot\ConfigBotRepository;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Tests\Support\EchoHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypeError;

use function array_keys;

final class ConfigBotRepositoryTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidDefinitions(): iterable
    {
        yield 'string entry' => ['invalid', 'max-bot.bots.broken must be an array.'];
        yield 'null entry' => [null, 'max-bot.bots.broken must be an array.'];
        yield 'string ID' => [['id' => '101'], 'max-bot.bots.broken.id must be the bot ID in MAX (an integer).'];
    }

    public function testBotsWithoutTokensAreReturned(): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([
            ['id' => 101],
            ['id' => 102, 'token' => null],
            ['id' => 103, 'token' => ''],
        ]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        self::assertCount(3, $repository->all());
        foreach ([101, 102, 103] as $id) {
            $definition = $repository->find($id);
            self::assertNotNull($definition);
            self::assertSame($id, $definition->id);
            self::assertFalse($definition->hasToken());
        }
    }

    public function testDefinitionsAreLoadedOnce(): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([
            ['id' => 101, 'token' => 'token-1', 'handlers' => ['echo' => EchoHandler::class]],
            ['id' => 102, 'token' => 'token-2'],
        ]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        $first = $repository->find(101);
        $definitions = $repository->all();

        self::assertCount(2, $definitions);
        self::assertSame([0, 1], array_keys($definitions));
        self::assertSame($first, $definitions[0]);
        self::assertSame(['echo' => EchoHandler::class], $definitions[0]->handlers);
        self::assertSame($definitions, $repository->all());
        self::assertSame($definitions[0], $repository->find(101));
        self::assertSame($definitions[1], $repository->find(102));
        self::assertNull($repository->find(999));
        self::assertSame('token-1', $repository->getToken(101));
        self::assertSame('token-2', $repository->getToken(102));

        self::assertNull($repository->getToken(999));
    }

    public function testDuplicateBotIdsAreRejected(): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([
            'first' => ['id' => 101],
            'second' => ['id' => 101],
        ]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('max-bot.bots.second.id contains a duplicate bot ID (101).');
        $repository->all();
    }

    public function testEmptyListIsCached(): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        self::assertSame([], $repository->all());
        self::assertSame([], $repository->all());
        self::assertNull($repository->find(101));
    }

    public function testGetTokenReturnsNullForEmptyToken(): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([['id' => 101, 'token' => '']]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        self::assertNull($repository->getToken(101));
    }

    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionsReportConfigPath(mixed $entry, string $message): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn(['broken' => $entry]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);
        $repository->all();
    }

    public function testParamsArePassedWithoutConversion(): void
    {
        foreach ([null, '', 'value', false, 0, 42, 1.5, [], ['shop_id' => 42], (object) ['shop_id' => 42]] as $params) {
            $config = $this->createMock(Repository::class);
            $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([
                ['id' => 101, 'token' => 'token-1', 'params' => $params],
            ]);
            $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

            self::assertSame($params, $repository->find(101)?->params);
        }
    }

    public function testRejectsTrueTypes(): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([
            ['id' => 101, 'token' => 'token-1', 'types' => true],
        ]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        $this->expectException(TypeError::class);
        $repository->all();
    }

    public function testSkipsDefinitionsWithoutId(): void
    {
        $config = $this->createMock(Repository::class);
        $config->expects(self::once())->method('get')->with('max-bot.bots')->willReturn([
            [],
            ['id' => 101],
            ['id' => null],
        ]);
        $repository = new ConfigBotRepository(new PackageConfig($config, self::createStub(Container::class)));

        $definitions = $repository->all();

        self::assertCount(1, $definitions);
        self::assertSame(101, $definitions[0]->id);
    }
}
