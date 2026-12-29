<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Container\Container;
use MaxMessenger\Laravel\Listeners\InitializeOctaneWorker;
use MaxMessenger\Laravel\Services\BotManagerService;
use PHPUnit\Framework\TestCase;

final class InitializeOctaneWorkerTest extends TestCase
{
    public function testResolvesBotManagerFromInjectedContainer(): void
    {
        $app = $this->createMock(Container::class);
        $app->expects(self::once())->method('make')->with(BotManagerService::class);

        (new InitializeOctaneWorker($app))->handle();
    }
}
