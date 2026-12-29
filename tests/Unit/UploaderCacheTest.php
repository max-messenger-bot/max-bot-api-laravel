<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Facades\MaxMultipartFormUploader;
use MaxMessenger\Laravel\Facades\MaxUploader;
use MaxMessenger\Laravel\Services\MaxMultipartFormUploaderService;
use MaxMessenger\Laravel\Services\MaxUploaderService;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class UploaderCacheTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<MaxUploader|MaxMultipartFormUploader>}>
     */
    public static function facades(): iterable
    {
        yield 'resumable' => [MaxUploader::class];
        yield 'multipart' => [MaxMultipartFormUploader::class];
    }

    public function testBothUploadersFollowMaxDefaultBot(): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $main = MaxUploader::viaBot();
        $mainMultipart = MaxMultipartFormUploader::viaBot();

        Max::setDefaultBot(self::SECOND);

        self::assertSame(Max::viaBot(), MaxUploader::viaBot()->getApiClient());
        self::assertSame(Max::viaBot(), MaxMultipartFormUploader::viaBot()->getApiClient());
        self::assertSame($main, MaxUploader::viaBot(self::MAIN));
        self::assertSame($mainMultipart, MaxMultipartFormUploader::viaBot(self::MAIN));
        self::assertSame($this->manager()->api(self::SECOND), Max::viaBot());

        Max::setDefaultBot(null);

        self::assertSame($main, MaxUploader::viaBot());
        self::assertSame($mainMultipart, MaxMultipartFormUploader::viaBot());
    }

    /**
     * @param class-string<MaxUploader|MaxMultipartFormUploader> $facade
     */
    #[DataProvider('facades')]
    public function testResetBeforeFirstUseIsAllowed(string $facade): void
    {
        $service = $this->application()->make(
            $facade === MaxUploader::class ? MaxUploaderService::class : MaxMultipartFormUploaderService::class,
        );
        $service->reset();
        $facade::reset();

        self::assertSame($this->manager()->api(), $facade::viaBot()->getApiClient());
    }

    /**
     * @param class-string<MaxUploader|MaxMultipartFormUploader> $facade
     */
    #[DataProvider('facades')]
    public function testResetExplicitBotPreservesOtherUploaderAndDefault(string $facade): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $main = $facade::viaBot();
        $second = $facade::viaBot(self::SECOND)->setTimeout(1234);

        $facade::reset(self::SECOND);

        $next = $facade::viaBot(self::SECOND);
        self::assertNotSame($second, $next);
        self::assertSame(0, $next->timeout);
        self::assertSame($second->getApiClient(), $next->getApiClient());
        self::assertSame($main, $facade::viaBot());
    }

    /**
     * @param class-string<MaxUploader|MaxMultipartFormUploader> $facade
     */
    #[DataProvider('facades')]
    public function testResetUsesCurrentDefaultBot(string $facade): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $this->config()->set('max-bot.default', self::MAIN);
        $main = $facade::viaBot()->setTimeout(1234);
        $second = $facade::viaBot(self::SECOND)->setTimeout(5678);

        $facade::reset();

        $nextMain = $facade::viaBot();
        self::assertNotSame($main, $nextMain);
        self::assertSame(0, $nextMain->timeout);
        self::assertSame($main->getApiClient(), $nextMain->getApiClient());
        self::assertSame($second, $facade::viaBot(self::SECOND));

        Max::setDefaultBot(self::SECOND);
        $facade::reset();

        $nextSecond = $facade::viaBot();
        self::assertNotSame($second, $nextSecond);
        self::assertSame(0, $nextSecond->timeout);
        self::assertSame($second->getApiClient(), $nextSecond->getApiClient());
        self::assertSame($nextMain, $facade::viaBot(self::MAIN));
    }
}
