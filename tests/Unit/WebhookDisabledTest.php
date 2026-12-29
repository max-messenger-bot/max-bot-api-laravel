<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Laravel\Tests\Support\TestCase;

final class WebhookDisabledTest extends TestCase
{
    public function testRouteIsNotRegistered(): void
    {
        self::assertFalse(Route::has('max-bot.webhook'));

        $this
            ->postJson('/max/webhook/100', self::messageCreated('hi'), [MaxBot::SECRET_HEADER => self::SECRET])
            ->assertNotFound();
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        /** @var Repository $config */
        $config = $app->make('config');
        $config->set('max-bot.webhook.enabled', false);
    }
}
