<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Contracts;

use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;

/**
 * Настраивает конфигурацию API перед созданием клиента и сам клиент после создания.
 */
interface ApiClientConfiguratorInterface
{
    /**
     * Настраивает созданный клиент.
     *
     * @param int $id Идентификатор бота в МАКС.
     */
    public function configureClient(MaxApiClient $client, int $id): void;

    /**
     * Настраивает конфигурацию после применения настроек пакета, до создания клиента.
     *
     * @param int $id Идентификатор бота в МАКС.
     */
    public function configureConfig(MaxApiConfig $config, int $id): void;
}
