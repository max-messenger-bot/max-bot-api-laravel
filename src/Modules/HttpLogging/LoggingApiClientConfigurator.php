<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Modules\HttpLogging;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use MaxMessenger\Bot\Contract\Http\HttpClientInterface;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Laravel\Contracts\ApiClientConfiguratorInterface;
use MaxMessenger\Laravel\Support\PackageConfig;

/**
 * Подключает запись HTTP-запросов и ответов в отдельные файлы в storage/max/logs/api.
 *
 * Для записи запросов API требуется регистрация в `api.configurators` и включённая настройка
 * `modules.http_logging.api_log_enabled`.
 *
 * Предназначен только для отладочных целей.
 */
final readonly class LoggingApiClientConfigurator implements ApiClientConfiguratorInterface
{
    public function __construct(
        private Application $app,
        private PackageConfig $packageConfig,
    ) {}

    public function configureClient(MaxApiClient $client, int $id): void {}

    public function configureConfig(MaxApiConfig $config, int $id): void
    {
        if ($this->packageConfig->boolean('modules.http_logging.api_log_enabled') !== true) {
            return;
        }

        $dir = $this->app->storagePath('max/logs/api');

        $client = $config->httpClient;
        $factory = function (MaxApiConfig $config) use ($client, $dir, $id): LoggingHttpClient {
            $transport = $this->resolveTransport($client, $config) ?? $config->makeCurlHttpClient();

            return new LoggingHttpClient($transport, $this->packageConfig, $dir, $id);
        };
        $config->setHttpClient($factory);

        if (($updatesClient = $config->httpClientForUpdates) !== null) {
            $factory = function (MaxApiConfig $config) use ($updatesClient, $dir, $id): ?LoggingHttpClient {
                $transport = $this->resolveTransport($updatesClient, $config);

                return $transport !== null ? new LoggingHttpClient($transport, $this->packageConfig, $dir, $id) : null;
            };
            $config->setHttpClientForUpdates($factory);
        }

        $uploaderClient = $config->httpClientForUploader;
        $factory = function (MaxApiConfig $config) use ($uploaderClient, $dir, $id): LoggingHttpClient {
            $transport = $this->resolveTransport($uploaderClient, $config)
                ?? $config->makeCurlHttpClient(useSystemCaCertificates: true);

            return new LoggingHttpClient($transport, $this->packageConfig, $dir, $id, false);
        };
        $config->setHttpClientForUploader($factory);
    }

    /**
     * @param HttpClientInterface|(Closure(MaxApiConfig): ?HttpClientInterface)|null $transport
     */
    private function resolveTransport(
        HttpClientInterface|Closure|null $transport,
        MaxApiConfig $config,
    ): ?HttpClientInterface {
        return $transport instanceof Closure ? $transport($config) : $transport;
    }
}
