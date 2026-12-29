<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\Model\Response\SendMessageResult;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Services\MaxService;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Support\TestCase;

use function array_map;

final class MaxServiceTest extends TestCase
{
    public function testDefaultBotCanBeChangedAndReset(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $max = new MaxService($this->manager());
        $fake = $max->fake();

        $max->sendMessageToUser(1, 'main');
        $max->setDefaultBot(self::SECOND);
        self::assertSame($this->manager()->api(self::SECOND), $max->viaBot());
        $max->sendMessageToUser(1, 'second');
        $max->setDefaultBot(null);
        $max->sendMessageToUser(1, 'main again');

        self::assertSame(
            [self::MAIN, self::SECOND, self::MAIN],
            array_map(static fn(RecordedRequest $request): int => $request->botId, $fake->recorded()),
        );
        self::assertSame(self::MAIN, $this->config()->get('max-bot.default'));
        self::assertSame(self::MAIN, $this->manager()->defaultId());
    }

    public function testDefaultBotDoesNotLeakIntoNextScope(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $manager = $this->manager();
        $service = $this->application()->make(MaxService::class);
        self::assertSame($service, $this->application()->make(MaxService::class));
        $fake = $service->fake();
        $service->setDefaultBot(self::SECOND);
        $service->sendMessageToUser(1, 'first request');

        $this->application()->forgetScopedInstances();

        $nextService = $this->application()->make(MaxService::class);
        self::assertNotSame($service, $nextService);
        self::assertSame($manager, $this->manager());
        $nextService->sendMessageToUser(1, 'second request');

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::MAIN && $request->getText() === 'second request');
    }

    public function testExplicitBotDoesNotChangeDefault(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $max = new MaxService($this->manager());
        $fake = $max->fake();

        self::assertSame($this->manager()->api(self::SECOND), $max->viaBot(self::SECOND));
        $max->viaBot(self::SECOND)->sendMessageToUser(1, 'explicit');
        $max->sendMessageToUser(1, 'default');

        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::MAIN && $request->getText() === 'default');
    }

    public function testFakeReplacesPreviouslyResolvedClient(): void
    {
        $max = new MaxService($this->manager());
        $api = $max->viaBot();
        $fake = $max->fake();

        self::assertNotSame($api, $max->viaBot());
        $max->sendMessageToUser(1, 'fake');

        $fake->assertMessageSent('fake');
    }

    public function testForwardsNamedArgumentsAndReturnsApiResult(): void
    {
        $max = new MaxService($this->manager());
        $fake = $max->fake();

        $message = $max->__call('sendMessageToUser', ['messageBody' => 'hello', 'userId' => 42]);

        self::assertInstanceOf(SendMessageResult::class, $message);
        $fake->assertMessageSent(static fn(RecordedRequest $request): bool
            => $request->botId === self::MAIN
            && $request->query['user_id'] === '42'
            && $request->getText() === 'hello');
    }

    public function testOverrideWorksWithoutConfiguredDefault(): void
    {
        $this->config()->set('max-bot.default', null);
        $this->setBots([
            self::FIRST => ['token' => 'token-first'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $max = new MaxService($this->manager());
        $max->fake();

        $max->setDefaultBot(self::SECOND);

        self::assertSame($this->manager()->api(self::SECOND), $max->viaBot());
    }

    public function testSupportsVoidApiMethods(): void
    {
        $max = new MaxService($this->manager());
        $fake = $max->fake();

        $max->deleteMessage('mid.1');

        $fake->assertSent('DELETE /messages*');
    }

    public function testUnknownBotThrowsOnlyWhenApiIsRequested(): void
    {
        $max = new MaxService($this->manager());
        $max->fake();
        $max->viaBot();
        $max->setDefaultBot(999);

        $this->expectException(BotNotFoundException::class);
        $this->expectExceptionMessage('Bot 999 is not found.');

        $max->viaBot();
    }
}
