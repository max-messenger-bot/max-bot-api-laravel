# Обработчики событий

Обработчик — класс с методами, отмеченными атрибутами SDK, или конфигуратор, реализующий
`MaxMessenger\Bot\Contract\BotConfiguratorInterface`.

В `global_handlers` задаются обработчики для всех ботов, а в `handlers` — обработчики по умолчанию.
Список конкретного бота задаётся в `bots.*.handlers` или в поле `handlers` записи в БД (строка с разделителем `|`).
Подробнее о настройках конкретного бота — в разделе [«Настройка ботов»](BotConfiguration.md).

Классы создаются через контейнер, поэтому в конструкторе доступно внедрение зависимостей
(включая `$botId` — идентификатор бота и `$botParams` — его дополнительные параметры).

## Регистрация обработчиков

В примере ниже показано, как задать глобальные обработчики и обработчики по умолчанию в `config/max-bot.php`.

```php
'global_handlers' => [
    MaxMessenger\Laravel\Modules\UpdateLog\UpdateLogConfigurator::class,
],
'handlers' => [App\Max\ShopHandler::class],
```

Пакет сначала подключает `global_handlers` в порядке перечисления. Затем подключаются обработчики конкретного бота.
Если его список равен `null`, используется `handlers` по умолчанию. Порядок подключения определяет порядок регистрации.
Пустой индивидуальный список (`[]` в конфигурации или пустая строка в БД) оставляет только глобальные обработчики.

## Регистрация обработчиков через атрибуты

Пример показывает, как отвечать на сообщения и команду `/start`.
В примере конфигурации выше класс `App\Max\ShopHandler::class` указан в списке `handlers`.

```php
namespace App\Max;

use MaxMessenger\Bot\MaxBot\Attribute\OnCommand;
use MaxMessenger\Bot\MaxBot\Attribute\OnMessageCreated;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;

final class ShopHandler
{
    #[OnMessageCreated]
    public function echo(MessageCreatedEvent $event): void
    {
        $event->reply('Вы написали: ' . $event->getMessage()->getText());
    }

    #[OnCommand('start')]
    public function start(MessageCreatedEvent $event): void
    {
        $event->reply('Добро пожаловать в магазин!');
    }
}
```

### Атрибуты событий SDK

Атрибуты находятся в пространстве имён `MaxMessenger\Bot\MaxBot\Attribute`, а классы событий —
в `MaxMessenger\Bot\MaxBot\Event`. Вы можете указать несколько атрибутов на одном публичном методе.

- `#[OnMessageCreated]` — создано сообщение.
- `#[OnMessageEdited]` — сообщение отредактировано.
- `#[OnMessageRemoved]` — сообщение удалено.
- `#[OnMessageCallback]` — нажата callback-кнопка.
- `#[OnCommand('start')]` — получена команда `/start`.
- `#[OnCommands]` — необработанная команда.
- `#[OnCallback('action')]` — нажатие callback-кнопки с текстовым payload.
- `#[OnCallbackJson('action')]` — нажатие callback-кнопки с JSON-payload.
- `#[OnCommentCreated]` — создан комментарий к посту в канале.
- `#[OnCommentEdited]` — комментарий отредактирован.
- `#[OnCommentRemoved]` — комментарий удалён.
- `#[OnBotStarted]` — пользователь запустил бота.
- `#[OnBotStopped]` — пользователь остановил бота.
- `#[OnBotAddedToChat]` — бот добавлен в чат или канал.
- `#[OnBotRemovedFromChat]` — бот удалён из чата или канала.
- `#[OnBotAdminPermissionsChanged]` — изменились права бота-администратора.
- `#[OnUserAddedToChat]` — пользователь добавлен в чат или канал.
- `#[OnUserRemovedFromChat]` — пользователь удалён из чата или канала.
- `#[OnChatTitleChanged]` — изменилось название чата.
- `#[OnDialogCleared]` — очищена история диалога с ботом.
- `#[OnDialogRemoved]` — удалён диалог с ботом.
- `#[OnDialogMuted]` — отключены уведомления в диалоге.
- `#[OnDialogUnmuted]` — включены уведомления в диалоге.
- `#[On('message_created')]` — обновление указанного типа.
- `#[OnUnknown]` — получено обновление неизвестного типа.
- `#[OnPrepare]` — перед остальными списками обработчиков.
- `#[OnFallback]` — событие осталось необработанным после предыдущих списков.
- `#[OnFinal]` — в конце обработки, даже если событие уже обработано.
- `#[OnException]` — при исключении во время обработки события.

[Документация атрибутов SDK][sdk-attribute-docs] · [Исходники атрибутов на GitHub][sdk-attribute-source]

[sdk-attribute-docs]: https://github.com/max-messenger-bot/max-bot-api-php/blob/main/docs/ProcessingEvents.md#регистрация-методов-объекта-через-атрибуты
[sdk-attribute-source]: https://github.com/max-messenger-bot/max-bot-api-php/tree/main/src/MaxBot/Attribute

## Регистрация обработчиков через `configure()`

Для настройки бота через конфигуратор вам нужно реализовать интерфейс SDK
`MaxMessenger\Bot\Contract\BotConfiguratorInterface`.

При регистрации конфигуратора SDK вызывает его метод `configure()`.

Чтобы конфигуратор зарегистрировал свои обработчики с атрибутами, вам нужно вызвать
`$bot->registerHandlersByAttributes($this)` внутри `configure()`.

Пример конфигуратора регистрирует команду `/status`, в ответ на которую бот сообщает свой идентификатор.
Класс подключается через те же списки `handlers` или `global_handlers`, что и обработчик с атрибутами:

```php
use MaxMessenger\Bot\Contract\BotConfiguratorInterface;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;

final class StatusHandler implements BotConfiguratorInterface
{
    public function __construct(
        private readonly int $botId,
    ) {}

    public function configure(MaxBot $bot): void
    {
        $bot->onCommand('status', function (MessageCreatedEvent $event): void {
            $event->reply("Бот {$this->botId} на связи");
        });
    }
}
```

Как пример реализации конфигуратора вы можете посмотреть
[`UpdateLogConfigurator`](../src/Modules/UpdateLog/UpdateLogConfigurator.php) из модуля «Журнал обновлений».

## Зависимости и параметры текущего бота

### Внедрение через конструктор

Для получения идентификатора и параметров бота через конструктор вам нужно объявить в нём `int $botId`
и `mixed $botParams`. Значения передаются по именам параметров. Вы можете объявить только нужные параметры.
Остальные зависимости разрешает контейнер. Внедрение работает и для глобальных обработчиков, и для конфигураторов
с методом `configure()`.

```php
final class ShopHandler
{
    public function __construct(
        private readonly int $botId,
        private readonly mixed $botParams,
    ) {}

    // В методах класса доступны $this->botId и $this->botParams.
}
```

### Создание через фабрику контейнера

При регистрации обработчика через `bind()` доступны те же значения: `botId` — идентификатор бота,
`botParams` — его поле `params` из конфигурации или БД.

```php
use App\Max\ShopHandler;
use Illuminate\Contracts\Container\Container;

// В методе register() сервис-провайдера приложения:
$this->app->bind(ShopHandler::class, function (Container $app, array $parameters): ShopHandler {
    return new ShopHandler(
        botId: $parameters['botId'],
        botParams: $parameters['botParams'],
    );
});
```

## Событие Laravel UpdateReceived

Событие Laravel `MaxMessenger\Laravel\Events\UpdateReceived` по умолчанию отключено.
Для включения вам нужно указать в `config/max-bot.php`:

```php
'events' => true,
```

Событие содержит идентификатор бота и объект `Update`. Например, в методе `boot()` сервис-провайдера приложения
вы можете зарегистрировать слушатель, который записывает идентификатор бота и тип обновления в лог:

```php
use Illuminate\Support\Facades\Event;
use MaxMessenger\Laravel\Events\UpdateReceived;

Event::listen(function (UpdateReceived $event) {
    logger()->info('MAX update', ['bot' => $event->botId, 'type' => $event->getUpdate()->getUpdateTypeRaw()]);
});
```

Этот слушатель приведён как пример подписки на `UpdateReceived`. Для записи обновлений и отладки HTTP вам нужно
подключить соответствующий встроенный модуль.

- Для сохранения входящих обновлений в БД — [«Журнал обновлений»](Modules/UpdateLog.md).
- Для записи исходящих HTTP-запросов и ответов API в файлы — [«Логирование HTTP»](Modules/HttpLogging.md).

Настройки записи результатов обработки событий и ошибок описаны в разделе
[«Журнал работы пакета»](ProcessingUpdates.md#журнал-работы-пакета).
Способы обработки ошибок описаны в руководстве [«Обработка ошибок»](ErrorHandling.md).

---

[Список документации](README.md) · [Главная страница](../README.md)
