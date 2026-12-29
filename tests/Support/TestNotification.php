<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Support;

use Illuminate\Notifications\Notification;
use MaxMessenger\Laravel\Notifications\MaxMessage;

final class TestNotification extends Notification
{
    public function __construct(
        private readonly MaxMessage|string $message,
    ) {
        $this->id = 'test-notification';
    }

    public function toMax(object $_notifiable): MaxMessage|string
    {
        return $this->message;
    }

    /**
     * @return list<string>
     */
    public function via(object $_notifiable): array
    {
        return ['max'];
    }
}
