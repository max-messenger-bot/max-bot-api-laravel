<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Services\MaxService;
use MaxMessenger\Laravel\Tests\Support\TestCase;

final class MaxFacadeTest extends TestCase
{
    public function testFacadeResolvesServiceFromContainer(): void
    {
        $service = $this->application()->make(MaxService::class);

        self::assertSame($service, Max::getFacadeRoot());
    }

    public function testFakeMatchesApiPathsRelativeToConfiguredBaseUrl(): void
    {
        $this->config()->set('max-bot.api.base_url', 'https://example.com/max-api/');
        $fake = Max::fake();

        $result = Max::sendMessageToUser(42, 'hello');

        self::assertSame('hello', $result->getMessage()->getText());
        $fake->assertMessageSent('hello');
        $fake->assertSent('POST /messages');
    }
}
