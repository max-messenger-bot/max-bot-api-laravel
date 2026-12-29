<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use LogicException;
use MaxMessenger\Bot\Model\MiniApp\InitData;
use MaxMessenger\Laravel\Http\MiniApp\MaxAppAuthenticator;
use MaxMessenger\Laravel\Http\MiniApp\Requests\MaxAppPhoneRequest;
use MaxMessenger\Laravel\Http\MiniApp\VerifiedInitData;
use MaxMessenger\Laravel\Tests\Support\TestCase;

use function hash_hmac;
use function time;

final class MaxAppPhoneRequestTest extends TestCase
{
    public function testPhoneAuthDateIsUnavailableBeforeValidation(): void
    {
        $request = new MaxAppPhoneRequest();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('MAX phone number has not been validated.');

        $request->getPhoneAuthDate();
    }

    public function testPhoneIsUnavailableBeforeValidation(): void
    {
        $request = new MaxAppPhoneRequest();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('MAX phone number has not been validated.');

        $request->getPhone();
    }

    public function testValidatesSignedPhoneUsingCustomFieldNames(): void
    {
        $phone = '79991234567';
        $authDate = time() * 1000;
        $token = $this->manager()->definition(self::MAIN)->getToken();
        $hash = hash_hmac('sha256', "authDate={$authDate}\nphone={$phone}\nuserId=42", $token);
        $request = new class extends MaxAppPhoneRequest {
            protected function getPhoneFieldNames(): array
            {
                return ['phone' => 'number', 'authDate' => 'signed_at', 'hash' => 'signature'];
            }
        };
        $request->initialize(
            request: ['number' => '+' . $phone, 'signed_at' => (string) $authDate, 'signature' => $hash],
            server: ['REQUEST_METHOD' => 'POST'],
        );
        $request->setContainer($this->application());
        $initData = new InitData([
            'auth_date' => (string) time(),
            'hash' => 'signature',
            'user' => '{"id":42,"first_name":"Ivan"}',
        ]);
        $request->attributes->set(MaxAppAuthenticator::ATTRIBUTE, new VerifiedInitData($initData, self::MAIN));

        $request->validateResolved();
        $request->validateResolved();

        self::assertSame('+' . $phone, $request->getPhone());
        self::assertSame($authDate, $request->getPhoneAuthDate());
    }
}
