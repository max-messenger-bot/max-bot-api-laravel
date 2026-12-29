<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use LogicException;
use MaxMessenger\Bot\Model\MiniApp\InitData;
use MaxMessenger\Laravel\Http\MiniApp\MaxAppAuthenticator;
use MaxMessenger\Laravel\Http\MiniApp\Requests\MaxAppRequest;
use MaxMessenger\Laravel\Http\MiniApp\VerifiedInitData;
use MaxMessenger\Laravel\Tests\Support\TestCase;

final class MaxAppRequestTest extends TestCase
{
    public function testAuthenticationResultIsUnavailableBeforeValidation(): void
    {
        $request = new MaxAppRequest();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('MAX app authorization data has not been validated.');

        $request->getVerifiedInitData();
    }

    public function testRepeatedValidationKeepsTheOriginalAuthenticationResult(): void
    {
        $request = new MaxAppRequest();
        $request->setContainer($this->application());
        $initData = new InitData([
            'auth_date' => '1700000000',
            'hash' => 'signature',
            'user' => '{"id":42}',
        ]);
        $result = new VerifiedInitData($initData, self::MAIN);
        $request->attributes->set(MaxAppAuthenticator::ATTRIBUTE, $result);
        $request->validateResolved();

        $request->attributes->set(MaxAppAuthenticator::ATTRIBUTE, new VerifiedInitData($initData, self::SECOND));
        $request->validateResolved();

        self::assertSame($result, $request->getVerifiedInitData());
        self::assertSame($initData, $request->getInitData());
        self::assertSame(self::MAIN, $request->getBotId());
    }
}
