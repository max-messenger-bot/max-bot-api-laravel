<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Laravel\Http\MiniApp\Exceptions\MaxHttpException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class MaxHttpExceptionTest extends TestCase
{
    public function testGettersReadCurrentResponseDataAndStatus(): void
    {
        $exception = MaxHttpException::badRequest('invalid_data', 'Invalid data.');

        self::assertSame('invalid_data', $exception->getJsonCode());
        self::assertSame('Invalid data.', $exception->getJsonMessage());
        self::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());

        $response = $exception->getResponse();
        $response->setData(['code' => 'invalid_hash', 'message' => 'Invalid signature.']);
        $response->setStatusCode(Response::HTTP_UNAUTHORIZED);

        self::assertSame('invalid_hash', $exception->getJsonCode());
        self::assertSame('Invalid signature.', $exception->getJsonMessage());
        self::assertSame(Response::HTTP_UNAUTHORIZED, $exception->getStatusCode());
    }
}
