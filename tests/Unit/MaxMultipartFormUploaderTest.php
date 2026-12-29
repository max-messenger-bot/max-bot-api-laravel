<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Facades\MaxMultipartFormUploader;
use MaxMessenger\Laravel\Services\MaxMultipartFormUploaderService;
use MaxMessenger\Laravel\Services\MaxService;
use MaxMessenger\Laravel\Tests\Support\TestCase;

final class MaxMultipartFormUploaderTest extends TestCase
{
    public function testDefaultBotCanBeChangedAndReset(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $main = MaxMultipartFormUploader::viaBot();
        $second = MaxMultipartFormUploader::viaBot(self::SECOND);

        self::assertSame($this->manager()->api(self::SECOND), $second->getApiClient());
        self::assertSame($main, MaxMultipartFormUploader::viaBot());

        Max::setDefaultBot(self::SECOND);
        self::assertSame($second, MaxMultipartFormUploader::viaBot());

        Max::setDefaultBot(null);
        self::assertSame($main, MaxMultipartFormUploader::viaBot());
        self::assertSame(self::MAIN, $this->config()->get('max-bot.default'));
    }

    public function testFacadeResolvesServiceAndForwardsNamedArguments(): void
    {
        self::assertSame(
            $this->application()->make(MaxMultipartFormUploaderService::class),
            MaxMultipartFormUploader::getFacadeRoot(),
        );
        $uploader = MaxMultipartFormUploader::setTimeout(timeout: 1234);

        self::assertSame(MaxMultipartFormUploader::viaBot(), $uploader);
        self::assertSame(1234, $uploader->timeout);
        self::assertSame($this->manager()->api(), MaxMultipartFormUploader::getApiClient());
    }

    public function testNewApiClientReplacesUploaderAfterFake(): void
    {
        $uploader = MaxMultipartFormUploader::viaBot();
        $this->manager()->fake();

        $nextUploader = MaxMultipartFormUploader::viaBot();

        self::assertNotSame($uploader, $nextUploader);
        self::assertSame($this->manager()->api(), $nextUploader->getApiClient());
    }

    public function testOverrideWorksWithoutConfiguredDefault(): void
    {
        $this->config()->set('max-bot.default', null);
        $this->setBots([
            self::FIRST => ['token' => 'token-first'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $service = new MaxMultipartFormUploaderService($this->application()->make(MaxService::class));
        Max::setDefaultBot(self::SECOND);

        self::assertSame($this->manager()->api(self::SECOND), $service->__call('getApiClient', []));
    }

    public function testScopeResetsDefaultBotAndUploaderSettings(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $service = $this->application()->make(MaxMultipartFormUploaderService::class);
        $main = $service->viaBot()->setTimeout(1234);
        Max::setDefaultBot(self::SECOND);

        $this->application()->forgetScopedInstances();

        $nextService = $this->application()->make(MaxMultipartFormUploaderService::class);
        self::assertNotSame($service, $nextService);
        self::assertNotSame($main, $nextService->viaBot());
        self::assertSame($this->manager()->api(self::MAIN), $nextService->viaBot()->getApiClient());
        self::assertSame(0, $nextService->viaBot()->timeout);
    }

    public function testUnknownBotThrowsWhenUploaderIsRequested(): void
    {
        Max::setDefaultBot(999);

        $this->expectException(BotNotFoundException::class);
        $this->expectExceptionMessage('Bot 999 is not found.');

        MaxMultipartFormUploader::viaBot();
    }
}
