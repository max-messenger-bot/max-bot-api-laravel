# Обработка ошибок

Когда из обработчика события бота выходит исключение, SDK передаёт его настроенным вами обработчикам ошибок.
Если исключение выходит за пределы SDK, пакет применяет правила `max-bot.suppress_exceptions`. При синхронной обработке
неподавленное исключение доходит до диспетчера, а при обработке в фоновой очереди — до воркера Laravel.

Условия повторной доставки Webhook и повтора заданий описаны в разделе
[«Ошибки и повторные попытки»](ProcessingUpdates.md#ошибки-и-повторные-попытки).

## Способы обработки ошибок

- [Обработчик исключений из событий](#исключения-из-обработчиков-событий) получает исключение и событие бота.
- [Глобальный обработчик обновлений](#глобальный-обработчик-обновлений) получает обновление и исключение,
  которое дошло до `MaxBot::handleUpdate()`.
- [Собственный диспетчер](#в-собственном-диспетчере) позволяет обработать исключения синхронной обработки и постановки
  задания в очередь.
- [Обработчик исключений Laravel и события очереди](#в-обработчике-исключений-laravel-и-событиях-очереди) позволяют
  регистрировать ошибки Webhook и `max:poll` и реагировать на сбои фоновых заданий.

## В компоненте бота

### Исключения из обработчиков событий

Чтобы обработать исключение из обработчика события, вы можете зарегистрировать обработчик исключений через класс
обработчика бота. Для этого вам нужно отметить публичный метод атрибутом `#[OnException]`.
Метод получает исключение `Throwable` и событие `BaseEvent`. Как подключить класс, описано в разделе
[«Регистрация обработчиков»](ProcessingEvents.md#регистрация-обработчиков).

```php
#[\MaxMessenger\Bot\MaxBot\Attribute\OnException]
public function logException(\Throwable $exception, \MaxMessenger\Bot\MaxBot\Event\BaseEvent $event): void
{
    logger()->warning('Ошибка обработчика МАКС', ['event' => $event::class]);
}
```

В методе `configure()` вы также можете зарегистрировать обработчик исключений вызовом `MaxBot::onException()`.

SDK вызывает все зарегистрированные обработчики, если они завершаются штатно. Возврат `true` или `$event->break()`
помечает событие как обработанное. Возврат `false` или `$event->continue()` также перехватывает исключение и сохраняет
за другими обработчиками возможность пометить событие как обработанное. Завершение без возвращаемого значения
само по себе исключение не перехватывает, поэтому в примере оно передаётся дальше.

### Глобальный обработчик обновлений

В `configure()` вы можете задать один обработчик через `setUpdateErrorHandler()`. Он получает `Update` и `Throwable`
при сбое фильтра, создания события или обработки события, если исключение дошло до `MaxBot::handleUpdate()`.
Каждый вызов `setUpdateErrorHandler()` заменяет предыдущий обработчик, а `null` отключает его.

```php
namespace App\Max;

use MaxMessenger\Bot\Contract\BotConfiguratorInterface;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Exceptions\TemporaryFailureExceptionInterface;
use Throwable;

final class BotUpdateErrorConfigurator implements BotConfiguratorInterface
{
    public function configure(MaxBot $bot): void
    {
        $bot->setUpdateErrorHandler(static function (Update $update, Throwable $exception): void {
            if ($exception instanceof TemporaryFailureExceptionInterface) {
                throw $exception;
            }

            report($exception);
        });
    }
}
```

Если глобальный обработчик вернулся штатно, `handleUpdate()` возвращает `false`, а пакет завершает попытку без запроса
повтора. Повторно выброшенное исключение доходит до Laravel-пакета.
Конфигурация [`max-bot.suppress_exceptions`](ProcessingUpdates.md#ошибки-и-повторные-попытки) по умолчанию разрешает
проброс исключений с `TemporaryFailureExceptionInterface`.

## В собственном диспетчере

Чтобы перехватывать ошибки на входе в обработку для Webhook и `max:poll`, вы можете реализовать
`MaxMessenger\Laravel\Update\UpdateDispatcherInterface`. Ваш диспетчер может передать обновление штатному
`UpdateDispatcher`. Если `queue.enabled` включён, штатный диспетчер поставит задание в очередь.
Иначе он запустит обработку сразу.

```php
namespace App\Max;

use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Update\UpdateDispatcher;
use MaxMessenger\Laravel\Update\UpdateDispatcherInterface;
use Throwable;

final class AppUpdateDispatcher implements UpdateDispatcherInterface
{
    public function __construct(private readonly UpdateDispatcher $dispatcher) {}

    public function dispatch(int $botId, Update $update): void
    {
        try {
            $this->dispatcher->dispatch($botId, $update);
        } catch (Throwable $exception) {
            logger()->warning('Сбой передачи обновления МАКС', ['bot' => $botId]);

            throw $exception;
        }
    }
}
```

Чтобы Webhook и `max:poll` использовали `AppUpdateDispatcher`, вам нужно привязать его к `UpdateDispatcherInterface`
в контейнере Laravel. Для этого вам нужно добавить вызов `$this->app->bind()` в метод `register()` сервис-провайдера
приложения.

```php
use App\Max\AppUpdateDispatcher;
use MaxMessenger\Laravel\Update\UpdateDispatcherInterface;

$this->app->bind(UpdateDispatcherInterface::class, AppUpdateDispatcher::class);
```

Диспетчер видит ошибки синхронной обработки и постановки задания в очередь. Задания в фоновой очереди вызывают
`UpdateProcessor` напрямую, поэтому ошибки их выполнения вам нужно обрабатывать в боте или на уровне воркера.
Слушатели Laravel `UpdateReceived` выполняются до вызова `MaxBot::handleUpdate()`. Пакет записывает ошибку слушателя
в журнал. Неподавленное исключение передаётся диспетчеру или воркеру в зависимости от способа обработки обновления.

## В обработчике исключений Laravel и событиях очереди

- Для общей регистрации ошибок вы можете настроить `withExceptions()` и `report()` в `bootstrap/app.php` на
  Laravel 11–13 или `reportable()` в `App\Exceptions\Handler::register()` на Laravel 10. Webhook и `max:poll` передают
  туда исключения диспетчера через `report()`. При сбое регистрации Webhook сохраняет исходный код ответа,
  а `max:poll` продолжает опрос.
- Для наблюдения за фоновыми заданиями вы можете подписаться на `Queue::exceptionOccurred()` при исключении во время
  попытки, `Queue::failing()` при окончательном сбое или событие `Illuminate\Queue\Events\JobTimedOut` при таймауте.
  Эти события также приходят для заданий других пакетов, поэтому при необходимости обработчик фильтрует задания МАКС.

---

[Список документации](README.md) · [Главная страница](../README.md)
