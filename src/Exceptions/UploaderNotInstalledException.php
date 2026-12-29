<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Exceptions;

/**
 * Пакет загрузчика файлов недоступен.
 */
final class UploaderNotInstalledException extends MaxLogicException
{
    public function __construct()
    {
        parent::__construct(
            'The max-messenger-bot/max-bot-uploader-php package is not available. Install it: '
            . 'composer require max-messenger-bot/max-bot-uploader-php:"*"',
        );
    }
}
