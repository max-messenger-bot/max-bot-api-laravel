# Тестирование

## Тестирование приложения

`Max::fake()` подменяет API для всех ботов: запросы не уходят в сеть, а записываются для проверок.
Примеры этого раздела выполняются внутри тестов Laravel-приложения с подключённым пакетом.
Подмена API сохраняет выбор ботов из конфигурации. Для теста вам нужно настроить бота с используемым идентификатором.

### Проверка отправки сообщения

В примере бот `123456` отправляет пользователю `987654` сообщение об отправке заказа.
Фейк записывает запрос, после чего проверки подтверждают текст, выбранного бота и вызов API:

```php
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;

$fake = Max::fake();

Max::viaBot(123456)->sendMessageToUser(987654, 'Заказ отправлен.');

$fake->assertMessageSent('Заказ отправлен.');
$fake->assertMessageSent(fn(RecordedRequest $request) => $request->botId === 123456);
$fake->assertSent('POST /messages');
```

Для отправки сообщения фейк предоставляет стандартный ответ.

### Доступные проверки

| Метод                                   | Что проверяет                                                          |
|-----------------------------------------|------------------------------------------------------------------------|
| `assertMessageSent($textOrCallback)`    | Отправлено сообщение с указанным текстом или удовлетворяющее условию   |
| `assertMessageNotSent($textOrCallback)` | Сообщение с указанным текстом или условием не отправлено               |
| `assertSent($patternOrCallback)`        | Записан запрос с указанным методом и путём или условием                |
| `assertNotSent($patternOrCallback)`     | Соответствующий запрос не записан                                      |
| `assertSentCount($count)`               | Общее число записанных запросов                                        |
| `assertNothingSent()`                   | Запросов не было                                                       |
| `assertWebhookSet($url, $botId)`        | Запрос регистрации Webhook содержит ожидаемые URL и идентификатор бота |

Например, `assertSent('PATCH /me/commands')` проверяет отправку списка команд.
В условиях доступен `RecordedRequest` с идентификатором бота, HTTP-методом, путём, параметрами и разобранным JSON-телом.

### Собственные ответы API

Для подмены ответа API собственными данными вам нужно задать заготовку по методу и пути:

```php
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;

$fake = Max::fake([
    'GET /me' => FakeResponse::fromArray([
        'user_id' => 123456,
        'first_name' => 'Bot',
        'is_bot' => true,
        'last_activity_time' => 0,
    ]),
]);

$bot = Max::viaBot(123456)->getMyInfo();

$this->assertSame(123456, $bot->getUserId());
$fake->assertSent('GET /me');
```

Пример возвращает данные бота без обращения к МАКС. В шаблонах путей поддерживается `*`.

Заготовки создаются через `FakeResponse::fromArray($data, $status = 200)`,
`FakeResponse::fromResponse($response)` или `FakeResponse::fromCallback($callback)`.
Callback получает `RecordedRequest` и возвращает массив данных либо `HttpResponseInterface`.

Подмена транспорта загрузки файлов показана в разделе [Загрузка медиафайлов](UploadingFiles.md).

### Приём Webhook

Для проверки передачи обновления из Webhook в очередь вам нужно отправить запрос к маршруту Webhook.
До загрузки маршрутов в тестовом окружении вам нужно включить `max-bot.webhook.enabled`
и настроить бота `123456` с секретом `секретное_слово`.

Для проверки постановки в очередь без выполнения задания вам нужно подменить очередь и отправить обновление:

```php
use Illuminate\Support\Facades\Bus;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Laravel\Jobs\ProcessUpdate;

Bus::fake();
config(['max-bot.queue.enabled' => true]);

$update = [
    'update_type' => 'bot_started',
    'timestamp' => 1700000000000,
    'chat_id' => 987654,
    'user' => [
        'user_id' => 987654,
        'first_name' => 'User',
        'is_bot' => false,
        'last_activity_time' => 0,
    ],
];
$content = json_encode($update, JSON_THROW_ON_ERROR);

$this->call('POST', '/max/webhook/123456', [], [], [], [
    MaxBot::SECRET_SERVER_KEY => 'секретное_слово',
    MaxBot::CONTENT_TYPE_SERVER_KEY => 'application/json',
    MaxBot::CONTENT_LENGTH_SERVER_KEY => strlen($content),
], $content)->assertOk();

Bus::assertDispatched(ProcessUpdate::class, fn(ProcessUpdate $job): bool => $job->botId === 123456);
```

Для проверки заголовков в контроллере вам нужно явно передать `Content-Length`.
Тест подтверждает приём обновления и постановку задания, а обработчик бота при подменённой очереди не выполняется.

## Проверка пакета

### Локальный запуск

Для запуска тестов пакета вам нужно установить зависимости и выполнить тесты из корня репозитория:

```sh
composer install
composer test
```

Статический анализ и стиль кода проверяются отдельно:

```sh
composer psalm
composer cs
```

### Ручная проверка пакета

Скрипт `tests/Manual/install.php` устанавливает или обновляет пакет в существующем тестовом Laravel-приложении.
Тестовое приложение можно развернуть локально или временно на отдельном стенде. Для проверки внутри МАКС вам нужно
открыть публичный HTTPS-адрес на время проверки.

1. Вам нужно установить зависимости разработки из корня репозитория пакета.

   ```sh
   composer install
   ```

2. Вам нужно создать файл `tests/Manual/.env` и задать в нём `LARAVEL_PATH` — абсолютный путь к корню существующего
   Laravel-приложения с установленными зависимостями Composer. Вам нужно указать количество ботов (от одного)
   в `BOT_COUNT` и задать их параметры с префиксами `BOT_1_`, `BOT_2_` и далее до `BOT_COUNT`.

   ```dotenv
   LARAVEL_PATH="/home/user/projects/laravel-test"
   BOT_COUNT=1

   BOT_1_ID=123456
   BOT_1_NAME="Тестовый бот"
   BOT_1_TOKEN="токен бота"
   BOT_1_MINI_APP_USERNAME=

   MINI_APP_AUTH_BOT_ID=123456
   ```

   `BOT_1_ID` — целочисленный идентификатор бота по умолчанию в МАКС. Значение `BOT_1_MINI_APP_USERNAME` записывается
   в `params.mini_app_username`. Если у бота нет мини-приложения, вы можете оставить это значение пустым.

   Для ручной отправки сообщений вам нужно добавить получателей в локальный `tests/Manual/.env`.
   Включайте в список только тестовые учётные записи и чаты. Установщик перенесёт список в `config/max-bot.php`
   тестового Laravel, а сервер разрешит отправку только получателям из этого списка.
   `RECIPIENT_N_CHAT` определяет, как API MAX интерпретирует `RECIPIENT_N_ID`.

   - Без `RECIPIENT_N_CHAT` или при `false` идентификатор передаётся как `user_id` для отправки напрямую пользователю.
   - При `RECIPIENT_N_CHAT=true` идентификатор передаётся как `chat_id` для отправки в личный диалог, групповой чат
     или канал.

   В личный диалог можно отправить сообщение по идентификатору пользователя или самого диалога.
   [Документация API MAX](https://dev.max.ru/docs-api/methods/POST/messages)

   ```dotenv
   RECIPIENT_COUNT=2
   RECIPIENT_1_ID=123456
   RECIPIENT_1_NAME="Тестовый пользователь"
   RECIPIENT_2_ID=-123456
   RECIPIENT_2_NAME="Тестовый диалог"
   RECIPIENT_2_CHAT=true
   ```

3. Вам нужно запустить скрипт из корня репозитория пакета.

   ```sh
   php tests/Manual/install.php
   ```

Скрипт добавляет в `composer.json` приложения локальный `path`-репозиторий и заменяет `config/max-bot.php`.
Скрипт добавляет в `.env` приложения следующие настройки, если они ещё не заданы.

```dotenv
MAX_BOT_WEBHOOK_ENABLED=true
MAX_BOT_WEBHOOK_LOG_ENABLED=false
MAX_BOT_MINI_APP_PATH="test-app"
```

`MAX_BOT_MINI_APP_PATH` задаёт путь тестового мини-приложения. Если в `.env` приложения нет `MAX_BOT_SECRET`,
скрипт генерирует пятизначное число, общее для всех тестовых ботов. Недостающие токены `MAX_BOT_<ID>_TOKEN`
скрипт берёт из `tests/Manual/.env`. Уже заданные значения в `.env` приложения сохраняются.
Затем `artisan migrate` применяет все ожидающие миграции приложения и пакета.

Установщик подключает `LoggingWebhookMiddleware` и добавляет настройку `webhook_log_enabled` в конфиг
тестового приложения. Чтобы включить логирование Webhook, задайте `MAX_BOT_WEBHOOK_LOG_ENABLED=true` в его `.env`.
[Логирование входящих запросов Webhook](Modules/HttpLogging.md#входящие-запросы-webhook)

#### Проверка обработки входящих сообщений

Установщик регистрирует тестовый обработчик `EchoHandler` в `config/max-bot.php`. Обработчик приветствует пользователя
при запуске бота, а в ответ на текстовое сообщение в личном диалоге или групповом чате возвращает текст сообщения,
идентификаторы пользователя и чата, а также тип беседы. Для проверки вам нужно настроить приём событий через
Webhook или Long Polling и отправить боту сообщение. [Получение событий](ProcessingUpdates.md)

#### Тестовое мини-приложение

Установщик настраивает автозагрузку тестовых контроллеров отправки сообщений и авторизации. Он подключает
`tests/Manual/routes/web.php` пакета в `routes/web.php` тестового Laravel-приложения и очищает кеш маршрутов.

Для запуска внутри МАКС вам нужно указать HTTPS-адрес мини-приложения в настройках тестового бота на платформе МАКС
для партнёров. При `MAX_BOT_MINI_APP_PATH=test-app` это, например, `https://example.com/test-app`. После сохранения
настроек вы можете открыть мини-приложение кнопкой в чате с ботом.
[Подключение мини-приложения к боту в МАКС](https://dev.max.ru/docs/webapps/introduction)

Для формирования ссылок и кнопок запуска вам нужно указать имя бота из его публичной ссылки в `BOT_n_MINI_APP_USERNAME`
в `tests/Manual/.env`.
В том же файле вам нужно задать `MINI_APP_AUTH_BOT_ID` — идентификатор бота для авторизации мини-приложения.

В тестовом мини-приложении вы можете:

- Узнать среду запуска и посмотреть значение стартового параметра, переданного через ссылку или кнопку.
- Отправить сообщение от выбранного бота настроенному получателю и добавить ссылку или кнопку запуска
  мини-приложения со стартовым параметром.
- Проверить авторизацию через `MaxAppAuthenticator`, middleware и `MaxAppRequest`, включая совместное использование
  middleware и `MaxAppRequest`, а также запросить номер телефона и проверить его подпись.
  [Авторизация мини-приложений](MiniAppAuth.md)

### Матрица совместимости

CI проверяет Laravel 10–13 с отдельным разрешением зависимостей для каждой комбинации:

| Laravel       | PHP в CI           | Orchestra Testbench |
|---------------|--------------------|---------------------|
| 10 (от 10.17) | 8.2, 8.3           | 8                   |
| 11            | 8.2, 8.3, 8.4      | 9                   |
| 12            | 8.2, 8.3, 8.4, 8.5 | 10                  |
| 13            | 8.3, 8.4, 8.5      | 11                  |

Минимальная версия Laravel 10.17 дополнительно проверяется на PHP 8.2.

### Проверка другой версии Laravel

Для проверки Laravel 10 вы можете использовать отдельную рабочую копию.
Следующие команды меняют её `composer.json` и установленные зависимости:

```sh
composer remove --dev vimeo/psalm --no-update
composer require --dev 'laravel/framework:10.*' --no-update
composer update --no-security-blocking
composer test
```

Psalm 7 проверяется отдельным заданием CI: его зависимости несовместимы с Laravel 10 и 11.
Для тестовой установки Laravel 10 и 11 отключается блокировка зависимостей по security advisories,
поскольку эти ветки содержат известные уязвимости. Это относится только к проверке совместимости;
пакет не меняет настройки безопасности Composer в приложении.

---

[Список документации](README.md) · [Главная страница](../README.md)
