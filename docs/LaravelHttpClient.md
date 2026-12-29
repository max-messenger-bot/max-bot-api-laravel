# HTTP-клиент Laravel

Запросы к API МАКС вы можете выполнять через фасад `Illuminate\Support\Facades\Http`. Так к ним применяются
глобальные настройки и middleware HTTP-клиента Laravel. В тестах вы можете подменять ответы через `Http::fake()`.
[Документация HTTP-клиента Laravel](https://laravel.com/docs/12.x/http-client)

## Адаптер PSR-18

Для примера вам нужно установить интерфейс PSR-18 и пакет `guzzlehttp/psr7` с фабриками PSR-17.
Если эти зависимости ещё не объявлены в вашем приложении, вы можете добавить их командой:

```sh
composer require psr/http-client guzzlehttp/psr7
```

В файле `app/Max/LaravelPsr18Client.php` вам нужно определить адаптер. Он передаёт метод, URL, заголовки и поток
тела исходного запроса в Laravel. Ответы `4xx` и `5xx` передаются в SDK для обработки, а ошибка соединения
преобразуется в сетевое исключение PSR-18.

```php
<?php

declare(strict_types=1);

namespace App\Max;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Выполняет запросы PSR-18 через HTTP-клиент Laravel.
 */
final readonly class LaravelPsr18Client implements ClientInterface
{
    public function __construct(private int $timeout)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        try {
            return Http::withOptions([
                'headers' => $request->getHeaders(),
                'connect_timeout' => 5,
                'timeout' => $this->timeout,
                'http_errors' => false,
                'allow_redirects' => false,
            ])->send($request->getMethod(), (string) $request->getUri(), [
                'body' => $request->getBody(),
            ])->toPsrResponse();
        } catch (ConnectionException $exception) {
            $previous = $exception->getPrevious();

            throw $previous instanceof ConnectException
                ? $previous
                : new ConnectException($exception->getMessage(), $request, $exception);
        }
    }
}
```

## Подключение к пакету

В файле `app/Max/LaravelHttpClientConfigurator.php` вам нужно определить конфигуратор. `PsrHttpClient` связывает
адаптер Laravel с SDK, а `HttpFactory` создаёт запросы и потоки PSR-7.

```php
<?php

declare(strict_types=1);

namespace App\Max;

use GuzzleHttp\Psr7\HttpFactory;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Bot\PsrHttpClient\PsrHttpClient;
use MaxMessenger\Laravel\Contracts\ApiClientConfiguratorInterface;

/**
 * Подключает HTTP-клиент Laravel к API МАКС.
 */
final class LaravelHttpClientConfigurator implements ApiClientConfiguratorInterface
{
    public function configureClient(MaxApiClient $client, int $id): void {}

    public function configureConfig(MaxApiConfig $config, int $id): void
    {
        $factory = new HttpFactory();

        $config->setHttpClient(new PsrHttpClient(new LaravelPsr18Client(10), $factory, $factory));
        $config->setHttpClientForUpdates(new PsrHttpClient(new LaravelPsr18Client(120), $factory, $factory));
    }
}
```

В существующем списке `api.configurators` файла `config/max-bot.php` вам нужно добавить класс конфигуратора:

```php
'api' => [
    'configurators' => [
        App\Max\LaravelHttpClientConfigurator::class,
    ],
],
```

Конфигуратор применяется ко всем ботам. Если вы используете [логирование HTTP](Modules/HttpLogging.md), вам нужно
расположить этот класс перед конфигуратором логирования, чтобы логирование обернуло новый транспорт.
[Порядок применения конфигураторов](ApiClientConfiguration.md#порядок-применения)

## Таймауты, TLS и загрузка файлов

- Таймауты в `Http::withOptions()` задаются в секундах. В примере обычные запросы ждут до 10 секунд, а Long Polling
  использует отдельный клиент с таймаутом 120 секунд. Параметры `api.connect_timeout` и `api.timeout` относятся
  к встроенному транспорту SDK.
- Для TLS используется хранилище доверенных сертификатов HTTP-клиента. Если в нём нет корневого сертификата
  Минцифры, вам нужно добавить его в хранилище окружения PHP или передать путь к доверенному PEM-файлу через
  опцию `verify` в `Http::withOptions()`. [Сертификаты TLS для API МАКС](TlsCertificates.md)
- Для передачи файлов по адресу, полученному от API, SDK по умолчанию использует отдельный cURL-клиент.
  Для загрузки через Laravel вы можете настроить клиент вызовом `setHttpClientForUploader()` в `configureConfig()`.
  Таймаут выбирается с учётом размера файлов и скорости соединения. [Загрузка медиафайлов](UploadingFiles.md)

## Проверка подключения

Если приложение использует кеш конфигурации, вам нужно его пересобрать через `php artisan config:cache`.
Чтобы долгоживущие процессы загрузили новую конфигурацию, вам нужно их перезапустить.
[Применение изменений](LongRunningWorkers.md#применение-изменений-настроек)

Для проверки на настроенном боте вы можете выполнить команду:

```sh
php artisan max:me
```

Команда запрашивает сведения о боте через `GET /me`. Тот же запрос вы можете проверить в тесте Laravel-приложения
через `Http::fake()`. В примере тест настраивает бота, подключает конфигуратор и проверяет запрос к подмене API:

```php
use App\Max\LaravelHttpClientConfigurator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MaxMessenger\Laravel\Facades\Max;

config([
    'max-bot.bots' => [['id' => 123456, 'token' => 'test-token']],
    'max-bot.api.base_url' => 'https://max.example.test',
    'max-bot.api.configurators' => [LaravelHttpClientConfigurator::class],
]);

Http::preventStrayRequests();
Http::fake([
    'https://max.example.test/me' => Http::response([
        'user_id' => 123456,
        'first_name' => 'Bot',
        'is_bot' => true,
    ]),
]);

$bot = Max::viaBot(123456)->getMyInfo();

$this->assertSame(123456, $bot->getUserId());
Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
    && $request->url() === 'https://max.example.test/me'
    && $request->hasHeader('Authorization', 'test-token'));
```

---

[Настройка API-клиента](ApiClientConfiguration.md) · [Список документации](README.md)
