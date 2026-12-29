<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Support;

use MaxMessenger\Laravel\Exceptions\TemporaryFailureExceptionInterface;
use RuntimeException;

final class RetryableTestException extends RuntimeException implements TemporaryFailureExceptionInterface {}
