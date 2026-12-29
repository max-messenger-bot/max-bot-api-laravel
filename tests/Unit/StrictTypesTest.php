<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Notifications\MaxMessage;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Laravel\Tests\Support\TestNotification;
use MaxMessenger\Laravel\Tests\Support\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

final class StrictTypesTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function invalidCommandDescriptions(): iterable
    {
        foreach (['integer' => 123, 'boolean' => false, 'array' => []] as $type => $value) {
            yield 'global ' . $type => [$value, false];
            yield 'override ' . $type => [$value, true];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: non-empty-string, 2: mixed, 3?: string}>
     */
    public static function invalidConfigValues(): iterable
    {
        yield 'boolean string' => ['boolean', 'events', 'false'];
        yield 'boolean array' => ['boolean', 'events', []];
        yield 'integer string' => ['integer', 'default', '100'];
        yield 'positive integer string' => ['positiveInt', 'queue.tries', '1'];
        yield 'positive integer zero' => ['positiveInt', 'queue.tries', 0];
        yield 'non-negative integer string' => ['nonNegativeInt', 'queue.timeout', '0'];
        yield 'non-negative integer negative' => ['nonNegativeInt', 'queue.timeout', -1];
        yield 'non-negative integer list scalar' => ['nonNegativeIntList', 'queue.backoff', 0];
        yield 'non-negative integer list with keys' => ['nonNegativeIntList', 'queue.backoff', [2 => 0]];
        yield 'string integer' => ['string', 'logging.channel', 123];
        yield 'array string' => ['array', 'handlers', 'handler'];
        yield 'strings scalar' => ['strings', 'handlers', 'handler'];
        yield 'strings integer element' => ['strings', 'handlers', ['handler', 123], '1'];
        yield 'strings null element' => ['strings', 'handlers', [null], '0'];
        yield 'strings array element' => ['strings', 'handlers', [[]], '0'];
        yield 'strings named element' => ['strings', 'handlers', ['alias' => false], 'alias'];
        yield 'strings dotted key' => ['strings', 'handlers', ['a.b' => false], 'a.b'];
    }

    #[DataProvider('invalidCommandDescriptions')]
    public function testCommandDescriptionsRejectWrongTypes(mixed $value, bool $override): void
    {
        Max::fake();
        if ($override) {
            $this->setBots([self::MAIN => ['token' => 'token-main', 'commands' => ['start' => $value]]]);
        } else {
            $this->config()->set('max-bot.commands', ['start' => $value]);
        }

        $this
            ->command('max:commands:sync')
            ->expectsOutputToContain('ERROR  [100] Описание команды "start" должно быть строкой или null.')
            ->assertFailed();
    }

    /**
     * @param non-empty-string $key
     */
    #[DataProvider('invalidConfigValues')]
    public function testConfigRejectsWrongTypes(
        string $method,
        string $key,
        mixed $value,
        ?string $element = null,
    ): void {
        $this->config()->set('max-bot.' . $key, $value);
        $config = $this->application()->make(PackageConfig::class);

        $this->expectException(ConfigurationException::class);
        $requirement = match ($method) {
            'nonNegativeInt' => ' a non-negative integer or null.',
            'nonNegativeIntList' => ' a list of non-negative integers or null.',
            'positiveInt' => ' a positive integer or null.',
            default => '',
        };
        $this->expectExceptionMessage($element !== null
            ? 'Element "' . $element . '" of max-bot.' . $key . ' must be a string.'
            : 'max-bot.' . $key . ' must be' . $requirement);
        match ($method) {
            'boolean' => $config->boolean($key),
            'integer' => $config->integer($key),
            'nonNegativeInt' => $config->nonNegativeInt($key),
            'nonNegativeIntList' => $config->nonNegativeIntList($key),
            'positiveInt' => $config->positiveInt($key),
            'string' => $config->string($key),
            'strings' => $config->strings($key),
            default => $config->array($key),
        };
    }

    public function testFullConfigKeyIsIncludedInError(): void
    {
        $this->config()->set('app.url', []);
        $config = $this->application()->make(PackageConfig::class);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('app.url must be a string or null.');
        $config->string('app.url', true);
    }

    public function testMissingConfigValuesReturnNull(): void
    {
        $config = $this->application()->make(PackageConfig::class);

        self::assertNull($config->array('missing'));
        self::assertNull($config->boolean('missing'));
        self::assertNull($config->integer('missing'));
        self::assertNull($config->nonNegativeInt('missing'));
        self::assertNull($config->nonNegativeIntList('missing'));
        self::assertNull($config->positiveInt('missing'));
        self::assertNull($config->string('missing'));
        self::assertNull($config->strings('missing'));
    }

    public function testNonNegativeIntListReportsInvalidElement(): void
    {
        $this->config()->set('max-bot.queue.backoff', [0, -1]);
        $config = $this->application()->make(PackageConfig::class);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Element "1" of max-bot.queue.backoff must be a non-negative integer.');
        $config->nonNegativeIntList('queue.backoff');
    }

    public function testNotificationDoesNotIgnoreInvalidRecipient(): void
    {
        Max::fake();

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('MAX notification route "user_id" must be an int or null.');
        (new TestUser(['user_id' => 'wrong']))->notify(new TestNotification(new MaxMessage('text')));
    }

    public function testNumericConfigPreservesValidValues(): void
    {
        $config = $this->application()->make(PackageConfig::class);
        $this->config()->set('max-bot.queue.tries', 1);
        $this->config()->set('max-bot.queue.timeout', 0);
        $this->config()->set('max-bot.queue.backoff', [0, 5]);

        self::assertSame(1, $config->positiveInt('queue.tries'));
        self::assertSame(0, $config->nonNegativeInt('queue.timeout'));
        self::assertSame([0, 5], $config->nonNegativeIntList('queue.backoff'));
    }

    public function testStringConfigPreservesEmptyValue(): void
    {
        $this->config()->set('max-bot.logging.channel', '');
        $config = $this->application()->make(PackageConfig::class);

        self::assertSame('', $config->string('logging.channel'));
    }

    public function testStringsConfigPreservesKeysAndValues(): void
    {
        $config = $this->application()->make(PackageConfig::class);
        $values = ['alias' => 'bot.handler', 5 => '', 9 => '123'];
        $this->config()->set('max-bot.handlers', $values);

        self::assertSame($values, $config->strings('handlers'));
        $this->config()->set('max-bot.handlers', []);
        self::assertSame([], $config->strings('handlers'));
        $this->config()->set('max-bot.handlers', null);
        self::assertNull($config->strings('handlers'));
    }
}
