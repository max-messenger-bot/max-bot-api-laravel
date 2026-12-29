<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use LogicException;
use MaxMessenger\Laravel\Bot\BotDefinition;
use PHPUnit\Framework\TestCase;

final class BotDefinitionTest extends TestCase
{
    public function testCredentialsAreAvailableWhenConfigured(): void
    {
        $definition = new BotDefinition(100, 'token', 'secret');

        self::assertTrue($definition->hasToken());
        self::assertTrue($definition->hasSecret());
        self::assertSame('token', $definition->getToken());
        self::assertSame('secret', $definition->getSecret());
    }

    public function testEmptyCredentialsAreAbsent(): void
    {
        foreach ([null, ''] as $value) {
            $definition = new BotDefinition(100, $value, $value);

            self::assertFalse($definition->hasToken());
            self::assertFalse($definition->hasSecret());

            foreach (['getSecret', 'getToken'] as $getter) {
                try {
                    $definition->{$getter}();
                    self::fail($getter . ' must reject an absent credential.');
                } catch (LogicException $exception) {
                    self::assertStringContainsString('Bot 100:', $exception->getMessage());
                }
            }
        }
    }
}
