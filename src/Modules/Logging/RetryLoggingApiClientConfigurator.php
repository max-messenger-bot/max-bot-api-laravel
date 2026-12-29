<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Modules\Logging;

use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Laravel\Contracts\ApiClientConfiguratorInterface;
use MaxMessenger\Laravel\Support\PackageConfig;
use Throwable;

use function sprintf;

/**
 * Подключает запись предупреждений о повторных попытках API-запросов в лог пакета.
 */
final readonly class RetryLoggingApiClientConfigurator implements ApiClientConfiguratorInterface
{
    public function __construct(
        private PackageConfig $packageConfig,
    ) {}

    public function configureClient(MaxApiClient $client, int $id): void
    {
        $packageConfig = $this->packageConfig;
        $client->setExceptionLogger(
            static function (string $method, Throwable $exception) use ($id, $packageConfig): void {
                try {
                    $message = sprintf('MAX bot %d: %s will be retried.', $id, $method);
                    $packageConfig->getLogger()->warning($message, ['exception' => $exception]);
                } catch (Throwable $loggingException) {
                    $packageConfig->getSafeExceptionHandler()->report($loggingException);
                }
            },
        );
    }

    public function configureConfig(MaxApiConfig $config, int $id): void {}
}
