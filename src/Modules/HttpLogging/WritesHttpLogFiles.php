<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Modules\HttpLogging;

use MaxMessenger\Laravel\Exceptions\MaxRuntimeException;

use function file_put_contents;
use function is_dir;
use function microtime;
use function mkdir;
use function random_int;
use function sprintf;
use function strlen;
use function umask;
use function unlink;

/**
 * Записывает файлы журнала HTTP-клиента и middleware Webhook.
 */
trait WritesHttpLogFiles
{
    /**
     * Сохраняет запись об HTTP-обмене в отдельный файл с идентификатором бота и временем записи в имени.
     */
    private function writeLogFile(string $directory, int|string $botId, string $data): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new MaxRuntimeException(sprintf('Cannot create HTTP log directory "%s".', $directory));
        }

        $time = (int) (microtime(true) * 1000.0);
        $path = sprintf('%s/max_%d_%s_%06d.data', $directory, $time, $botId, random_int(0, 999_999));
        $previousMask = umask(0o077);
        try {
            $written = @file_put_contents($path, $data, LOCK_EX);
        } finally {
            umask($previousMask);
        }

        if ($written !== strlen($data)) {
            @unlink($path);

            throw new MaxRuntimeException(sprintf('Cannot write HTTP log file "%s".', $path));
        }
    }
}
