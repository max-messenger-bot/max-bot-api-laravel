# Отправка сообщений

Фасад `MaxMessenger\Laravel\Facades\Max` предоставляет методы SDK `MaxApiClient` и использует настроенный
в приложении бот по умолчанию. В примерах `$userId` — идентификатор пользователя, `$chatId` — идентификатор диалога
или группового чата, а `$channelId` — идентификатор канала в МАКС.

## Сообщение пользователю

Для отправки личного сообщения передайте идентификатор пользователя и текст в `sendMessageToUser()`.
Отправка доступна после того, как пользователь запустит бота в личном диалоге.

```php
use MaxMessenger\Laravel\Facades\Max;

$result = Max::sendMessageToUser($userId, 'Привет! Подробнее: https://example.com/news');
```

## Сообщение в чат

Метод `sendMessageToChat()` отправляет сообщение в диалог или групповой чат по его идентификатору.

```php
use MaxMessenger\Laravel\Facades\Max;

$result = Max::sendMessageToChat($chatId, 'Привет, чат! Подробнее: https://example.com/news');
```

## Пост в канал

Для публикации поста передайте идентификатор канала в `sendMessageToChat()`.
Публикация доступна боту с правами администратора канала и разрешением `write`.

```php
use MaxMessenger\Laravel\Facades\Max;

$result = Max::sendMessageToChat($channelId, "Новости проекта\nВыпущена новая версия: https://example.com/releases");
```

Параметры совпадают с отправкой в чат. В `$chatId` передаётся идентификатор канала.

## Универсальный метод sendMessage

В `sendMessage()` передайте идентификатор пользователя в `$userId` или идентификатор чата либо канала в `$chatId`.
Для другого параметра получателя укажите `null`.

```php
use MaxMessenger\Laravel\Facades\Max;

// Личное сообщение.
$result = Max::sendMessage(
    userId: $userId,
    chatId: null,
    messageBody: 'Привет! Подробнее: https://example.com/news',
);

// Сообщение в чат. Для поста в параметр chatId передаётся $channelId.
$result = Max::sendMessage(
    userId: null,
    chatId: $chatId,
    messageBody: 'Новости: https://example.com/news',
);
```

## Содержимое и результат отправки

Методы отправки возвращают `SendMessageResult` с информацией о созданном сообщении или посте.
Текст можно передать объектом `NewMessageBody`, чтобы настроить форматирование, вложения и другие параметры.
Например, сообщение с HTML-форматированием:

```php
use MaxMessenger\Bot\Model\Enum\TextFormat;
use MaxMessenger\Bot\Model\Request\NewMessageBody;
use MaxMessenger\Laravel\Facades\Max;

$result = Max::sendMessageToUser($userId, new NewMessageBody(
    '<b>Заказ отправлен.</b> Трек-номер: 123',
    format: TextFormat::Html,
));

$messageId = $result->getMessage()->getBody()->getMid();
```

Для последующего редактирования или удаления сообщения сохраните его идентификатор.
Примеры вложений и клавиатур доступны в
[документации SDK](https://github.com/max-messenger-bot/max-bot-api-php/blob/main/docs/SendingMessages.md).

## Выбор бота

### Один вызов от конкретного бота

Для отправки от конкретного бота вызовите `viaBot()` с его идентификатором в МАКС.
Это не меняет бота по умолчанию для остальных вызовов:

```php
use MaxMessenger\Laravel\Facades\Max;

Max::viaBot(123456)->sendMessageToChat($chatId, 'Привет от выбранного бота!');
```

`Max::viaBot()` без аргумента возвращает API-клиент текущего бота по умолчанию.

### Смена бота на время запроса или задания

Метод `setDefaultBot()` меняет бота по умолчанию на время текущего запроса или задания очереди:

```php
use MaxMessenger\Laravel\Facades\Max;

Max::setDefaultBot(123456);
Max::sendMessageToChat($chatId, 'Привет от другого бота!');
Max::setDefaultBot(null); // Вернуться к боту из настроек пакета.
```

Выбор через `setDefaultBot()` сбрасывается при завершении жизненного цикла запроса или задания очереди,
в том числе в Laravel Octane. Настройки пакета при этом не меняются.

## Использование без фасада

Во всех трёх вариантах экземпляр нужного класса можно получить через внедрение зависимостей
или напрямую из контейнера Laravel через `app(ИмяКласса::class)`.

- `MaxService` предоставляет те же методы отправки и выбора бота, что и фасад.
- `MaxApiClient` даёт прямой доступ к методам SDK для бота по умолчанию.
- `BotManagerService` возвращает `MaxApiClient` для указанного бота через метод `api($botId)`.

Особенности кеширования ботов и зависимостей обработчиков описаны в разделе
[Octane и долгоживущие процессы](LongRunningWorkers.md).

### Через `MaxService`

В примере сервис приложения отправляет личные сообщения, сообщения в чат и посты в канал.

```php
namespace App\Services;

use MaxMessenger\Bot\Model\Response\SendMessageResult;
use MaxMessenger\Laravel\Services\MaxService;

final class MessageSender
{
    public function __construct(private readonly MaxService $max) {}

    public function sendPost(int $channelId): SendMessageResult
    {
        return $this->max->sendMessageToChat(
            chatId: $channelId,
            messageBody: 'Новый выпуск: https://example.com/releases',
        );
    }

    public function sendToChat(int $chatId): SendMessageResult
    {
        return $this->max->sendMessageToChat(
            chatId: $chatId,
            messageBody: 'Новости чата: https://example.com/news',
        );
    }

    public function sendToUser(int $userId): SendMessageResult
    {
        return $this->max->sendMessageToUser(
            userId: $userId,
            messageBody: 'Привет! Подробнее: https://example.com/news',
        );
    }
}
```

Универсальный метод и выбор бота также доступны через внедрённый сервис `$this->max`:

```php
$result = $this->max->sendMessage(
    userId: null,
    chatId: $chatId,
    messageBody: 'Новости: https://example.com/news',
);

$result = $this->max->viaBot(123456)->sendMessageToChat(
    chatId: $channelId,
    messageBody: 'Пост от выбранного бота: https://example.com/news',
);
```

### Через `MaxApiClient`

```php
namespace App\Services;

use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\Model\Response\SendMessageResult;

final class DefaultBotMessageSender
{
    public function __construct(private readonly MaxApiClient $api) {}

    public function sendToChat(int $chatId): SendMessageResult
    {
        return $this->api->sendMessageToChat($chatId, 'Новости чата');
    }
}
```

### Через `BotManagerService`

Вызов `$this->bots->api()` без аргумента вернёт клиент бота по умолчанию.

```php
namespace App\Services;

use MaxMessenger\Bot\Model\Response\SendMessageResult;
use MaxMessenger\Laravel\Services\BotManagerService;

final class SelectedBotMessageSender
{
    public function __construct(private readonly BotManagerService $bots) {}

    public function sendToChat(int $botId, int $chatId): SendMessageResult
    {
        return $this->bots->api($botId)->sendMessageToChat($chatId, 'Новости чата');
    }
}
```

`BotManagerService` также возвращает описания ботов и их обработчики и формирует URL вебхуков.

---

[Список документации](README.md) · [Главная страница](../README.md)
