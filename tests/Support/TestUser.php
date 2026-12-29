<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Support;

use Illuminate\Notifications\Notifiable;

final class TestUser
{
    use Notifiable;

    /**
     * @param array<string, mixed>|int|null $route
     */
    public function __construct(
        private readonly array|int|null $route,
    ) {}

    /**
     * @return array<string, mixed>|int|null
     */
    public function routeNotificationForMax(): array|int|null
    {
        return $this->route;
    }
}
