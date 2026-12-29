<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Manual\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaxMessenger\Bot\Model\MiniApp\InitData;
use MaxMessenger\Laravel\Http\MiniApp\MaxAppAuthenticator;
use MaxMessenger\Laravel\Http\MiniApp\Requests\MaxAppPhoneRequest;
use MaxMessenger\Laravel\Http\MiniApp\Requests\MaxAppRequest;
use MaxMessenger\Laravel\Http\MiniApp\VerifiedInitData;
use MaxMessenger\Laravel\Tests\Manual\Requests\TestMaxRequest;

use function gmdate;
use function response;

final class MaxAuthTestController
{
    public function direct(Request $request, MaxAppAuthenticator $authenticator): JsonResponse
    {
        $result = $authenticator->authenticate($request, TestMaxRequest::configuredBotId());

        return $this->result($result->getInitData());
    }

    public function maxRequest(MaxAppRequest $request): JsonResponse
    {
        return $this->result($request->getInitData());
    }

    public function middleware(Request $request): JsonResponse
    {
        /** @var VerifiedInitData $result */
        $result = $request->attributes->get(MaxAppAuthenticator::ATTRIBUTE);

        return $this->result($result->getInitData());
    }

    public function phone(MaxAppPhoneRequest $request): JsonResponse
    {
        return response()->json([
            'phone' => $request->getPhone(),
            'authDate' => $request->getPhoneAuthDate(),
        ])->header('Cache-Control', 'no-store');
    }

    public function testMaxRequest(TestMaxRequest $request): JsonResponse
    {
        return $this->result($request->getInitData());
    }

    private function result(InitData $initData): JsonResponse
    {
        $chat = $initData->getChat();

        return response()->json([
            'userId' => (string) $initData->getUser()->getId(),
            'chatId' => $chat === null ? null : (string) $chat->getId(),
            'authDate' => gmdate(DATE_ATOM, $initData->getAuthDate()),
        ]);
    }
}
