<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\Model\Response\MessageCreatedUpdate;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Events\UpdateReceived;
use MaxMessenger\Laravel\Tests\Support\TestCase;

use function serialize;
use function unserialize;

final class UpdateReceivedTest extends TestCase
{
    public function testEventReusesUpdateInstance(): void
    {
        $update = Update::newFromData(self::messageCreated('hi'));
        $event = new UpdateReceived(self::MAIN, $update);

        self::assertSame($update, $event->update);
        self::assertSame($update, $event->getUpdate());
        self::assertSame($event->getUpdate(), $event->getUpdate());
    }

    public function testSerializationDoesNotIncludeSdkCaches(): void
    {
        $data = self::messageCreated('hi');
        $update = Update::newFromData($data);
        self::assertInstanceOf(MessageCreatedUpdate::class, $update);
        $event = new UpdateReceived(self::MAIN, $update);
        $serialized = serialize($event);

        $message = $update->getMessage();
        $message->getSender();

        self::assertSame($serialized, serialize($event));

        $restored = unserialize($serialized, ['allowed_classes' => [UpdateReceived::class]]);

        self::assertInstanceOf(UpdateReceived::class, $restored);
        self::assertSame(self::MAIN, $restored->botId);
        self::assertInstanceOf(MessageCreatedUpdate::class, $restored->update);
        self::assertSame($data, $restored->update->getRawData());
        self::assertNotSame($update, $restored->update);
        self::assertNotSame($message, $restored->update->getMessage());
        self::assertSame('hi', $restored->update->getMessage()->getBody()->getText());
    }
}
