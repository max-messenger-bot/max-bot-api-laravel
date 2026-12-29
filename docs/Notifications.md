# Уведомления

Канал `max` позволяет отправлять уведомления Laravel через настроенного бота.
Он регистрируется пакетом автоматически.

## Класс уведомления

Пример уведомления об отправке заказа для файла `app/Notifications/OrderShipped.php`.
Метод `via()` выбирает канал `max`, а `toMax()` формирует сообщение от бота `123456`.

```php
namespace App\Notifications;

use Illuminate\Notifications\Notification;
use MaxMessenger\Laravel\Notifications\MaxMessage;

final class OrderShipped extends Notification
{
    public function toMax(object $notifiable): MaxMessage
    {
        return (new MaxMessage())
            ->bot(123456)
            ->line('Заказ отправлен.')
            ->line('**Трек-номер:** 123')
            ->markdown();
    }

    public function via(object $notifiable): array
    {
        return ['max'];
    }
}
```

## Получатель уведомления

Получатель берётся из сообщения (`toUser()`, `toChat()`) или из метода уведомляемого объекта.
В модели пользователя с трейтом `Illuminate\Notifications\Notifiable` можно определить маршрут по полю `max_user_id`.
Для этого вам нужно вернуть из `routeNotificationForMax()` целочисленный идентификатор пользователя или `null`:

```php
public function routeNotificationForMax(): ?int
{
    return $this->max_user_id;
}
```

Для выбора чата и бота через маршрут вам нужно вернуть массив вместо идентификатора пользователя:

```php
public function routeNotificationForMax(): array
{
    return ['chat_id' => $this->max_chat_id, 'bot' => 654321];
}
```

В полях `user_id`, `chat_id` и `bot` вам нужно передавать целые числа или `null`.
В маршруте вам нужно выбрать одного получателя: `user_id` либо `chat_id`.

Получатель из сообщения имеет приоритет над получателем из маршрута. Бот выбирается независимо:
из сообщения, затем из маршрута, затем используется бот по умолчанию.

## Отправка

После настройки маршрута вы можете отправить уведомление через модель пользователя:

```php
use App\Notifications\OrderShipped;

$user->notify(new OrderShipped());
```

В примере `$user` — модель с трейтом `Notifiable` и маршрутом `routeNotificationForMax()`.
Если маршрут вернул `null` и получатель не задан в сообщении, отправки не будет.

## Текст, шаблоны и вложения

Ниже приведены варианты метода `toMax()` для класса уведомления. Во всех вариантах `via()` возвращает `['max']`,
как в примере `OrderShipped` выше.

### Простой текст

Метод возвращает обычную строку. Получатель берётся из маршрута модели.

```php
public function toMax(object $notifiable): string
{
    return 'Заказ № 123 принят.';
}
```

### Статус доставки в личном сообщении

Уведомление отправляет статус, трек-номер и ссылку пользователю `987654321` в МАКС. `line()` добавляет строки,
`markdown()` включает форматирование, `silent()` отключает push, а `disableLinkPreview()` скрывает предпросмотр ссылки.

```php
public function toMax(object $notifiable): MaxMessage
{
    return (new MaxMessage('**Заказ № 123 отправлен.**'))
        ->line('Трек-номер: 456789')
        ->line('[Отследить заказ](https://example.com/orders/123)')
        ->markdown()
        ->toUser(987654321)
        ->silent()
        ->disableLinkPreview();
}
```

### Сообщение в чат склада из шаблона Blade

`view()` передаёт номер заказа в шаблон, `html()` включает HTML-форматирование, а `toChat()` выбирает чат склада
по его идентификатору в МАКС.

```php
public function toMax(object $notifiable): MaxMessage
{
    return (new MaxMessage())
        ->view('max.warehouse-shipment', ['orderNumber' => 123])
        ->html()
        ->toChat(-123456789);
}
```

Пример шаблона для файла `resources/views/max/warehouse-shipment.blade.php`.

```blade
<b>Заказ № {{ $orderNumber }}</b> передан в доставку.
```

### Накладная с кнопкой отслеживания

`body()` передаёт готовое тело SDK с накладной и кнопкой «Отследить заказ». Для вложения нужен токен файла.
[Загрузка файлов](UploadingFiles.md)

```php
public function toMax(object $notifiable): MaxMessage
{
    $fileToken = 'токен-загруженного-файла';
    $body = new \MaxMessenger\Bot\Model\Request\NewMessageBody('Накладная к заказу № 123.');
    $body->addFileAttachment($fileToken);
    $body->addInlineKeyboard()->addLinkButton('Отследить заказ', 'https://example.com/orders/123');

    return (new MaxMessage())->body($body)->bot(123456);
}
```

При вызове `body()` текст, вложения, формат и настройка push-уведомлений берутся из готового тела SDK.
[Отправка сообщений](SendingMessages.md)

## Ошибки отправки

При ошибке подготовки тела сообщения или запроса к API канал вызывает событие Laravel `NotificationFailed`
и повторно выбрасывает исходное исключение. Ошибки типа результата `toMax()` и формата маршрута
выбрасываются до этого этапа.

---

[Список документации](README.md) · [Главная страница](../README.md)
