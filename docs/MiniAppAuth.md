# Авторизация мини-приложений МАКС

**Оглавление**

- [Типы проверок](#типы-проверок)
  - [Middleware](#middleware)
  - [MaxAppRequest](#maxapprequest)
  - [MaxAppPhoneRequest](#maxappphonerequest)
  - [MaxAppAuthenticator](#maxappauthenticator)
- [Атрибут запроса после проверки](#атрибут-запроса-после-проверки)
- [Ошибки проверки](#ошибки-проверки)

Строку `window.WebApp.initData` вам нужно передавать в заголовке `X-Max-App-Auth` при каждом запросе к защищённому
маршруту в том виде, в котором её вернул MAX Bridge.
[Проверка данных запуска в документации МАКС](https://dev.max.ru/docs/webapps/validation/)

```javascript
const response = await fetch('/max-app/profile', {
    headers: { 'X-Max-App-Auth': window.WebApp.initData },
});
```

## Типы проверок

### Middleware

Пакет регистрирует алиас `max.app.auth`. Без параметра middleware использует [бота по умолчанию](BotConfiguration.md).
Для выбора другого бота вам нужно указать его идентификатор в МАКС, например `->middleware('max.app.auth:123456')`.

Второй параметр задаёт допустимый возраст данных запуска в секундах. Например, `max.app.auth:123456,300`
задаёт 300 секунд для бота `123456`, а `max.app.auth:,300` — для бота по умолчанию. Если второй параметр
пустой или пропущен, используется `mini_app.init_data_max_age`.

В примере middleware `max.app.auth` проверяет данные запуска перед вызовом обработчика маршрута `/max-app/profile`.
После успешной проверки обработчик читает `VerifiedInitData` из атрибута `MaxAppAuthenticator::ATTRIBUTE`
и возвращает идентификаторы пользователя и бота, токеном которого проверена подпись.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use MaxMessenger\Laravel\Http\MiniApp\MaxAppAuthenticator;
use MaxMessenger\Laravel\Http\MiniApp\VerifiedInitData;

Route::get('/max-app/profile', function (Request $request): array {
    /** @var VerifiedInitData $result */
    $result = $request->attributes->get(MaxAppAuthenticator::ATTRIBUTE);

    return [
        'user_id' => $result->getInitData()->getUser()->getId(),
        'bot_id' => $result->getBotId(),
    ];
})->middleware('max.app.auth');
```

### `MaxAppRequest`

Чтобы использовать `MaxAppRequest`, вам нужно указать его как тип аргумента контроллера или обработчика маршрута.
Laravel проверит данные запуска до вызова обработчика.

- `getInitData()` возвращает проверенный объект `InitData`.
- `getBotId()` возвращает идентификатор бота, токеном которого проверена подпись.
- `getVerifiedInitData()` возвращает `VerifiedInitData` с проверенным объектом `InitData` и идентификатором бота.

```php
use Illuminate\Support\Facades\Route;
use MaxMessenger\Laravel\Http\MiniApp\Requests\MaxAppRequest;

Route::get('/max-app/profile', function (MaxAppRequest $request): array {
    return [
        'user_id' => $request->getInitData()->getUser()->getId(),
        'bot_id' => $request->getBotId(),
    ];
});
```

`MaxAppRequest` использует бота по умолчанию.
Другого бота можно выбрать через middleware или наследника `MaxAppRequest`.

Для выбора бота через middleware вам нужно добавить к маршруту `->middleware('max.app.auth:123456')`,
где `123456` — идентификатор бота в МАКС. После проверки `MaxAppRequest` использует результат, сохранённый middleware.

Для выбора бота через наследника вам нужно создать наследника `MaxAppRequest` и вернуть идентификатор бота
в переопределённом методе `getRequestedBotId()`. Затем укажите класс наследника как тип аргумента обработчика.

Чтобы задать допустимый возраст данных запуска для формы, переопределите `getInitDataMaxAge()` и верните число секунд.
Форма использует этот возраст, когда сама проверяет данные. При `null` действует настройка пакета.

В наследнике вы также можете определить `rules()` для валидации полей запроса и `authorize()` для проверки прав
пользователя. Оба метода могут читать проверенные данные через `getInitData()`.

Если вы используете оба способа и ID ботов различаются, `MaxAppRequest` повторно проверит данные запуска токеном бота,
ID которого возвращает `getRequestedBotId()`. Указывать разные ID в этой связке смысла нет, так как данные запуска
подписаны токеном одного бота и проверка токеном другого бота завершится отказом.

`MaxAppRequest` сохраняет исходный результат проверки. Если позже атрибут запроса изменится,
`getInitData()` и `getBotId()` продолжат возвращать значения из исходного результата.

После проверки данных запуска Laravel вызывает `authorize()`, если он определён в наследнике `MaxAppRequest`.
Если метод возвращает `false`, Laravel отвечает HTTP 403. Если доступ разрешён, Laravel проверяет поля запроса
по правилам из `rules()`, если они заданы.

### `MaxAppPhoneRequest`

По умолчанию `getPhoneMaxAge()` возвращает `null`, и для подписи номера телефона применяется лимит SDK по умолчанию.
Чтобы изменить этот лимит, переопределите `getPhoneMaxAge()` в наследнике `MaxAppPhoneRequest` и верните
положительное целое число секунд.

### `MaxAppAuthenticator`

Вы можете внедрить `MaxAppAuthenticator` в контроллер или создать его через `new MaxAppAuthenticator($bots, $config)`,
где `$bots` — экземпляр `BotManagerService`, а `$config` — экземпляр `PackageConfig`.
Для проверки вам нужно передать текущий запрос в `authenticate($request)` для бота по умолчанию
или в `authenticate($request, 123456)` для бота с указанным идентификатором.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use MaxMessenger\Laravel\Http\MiniApp\MaxAppAuthenticator;

Route::get('/max-app/profile', function (Request $request, MaxAppAuthenticator $authenticator): array {
    $result = $authenticator->authenticate($request);

    return [
        'user_id' => $result->getInitData()->getUser()->getId(),
        'bot_id' => $result->getBotId(),
    ];
});
```

При успехе `authenticate()` также возвращает `VerifiedInitData`. В нём доступны методы `getInitData()` и `getBotId()`.

При отказе `authenticate()` выбрасывает `MaxMessenger\Laravel\Http\MiniApp\Exceptions\MaxHttpException` с JSON-ответом.
Laravel отправляет готовый ответ клиенту. Если вы вызываете `authenticate()` в контроллере и хотите изменить формат
ошибки, перехватите `MaxHttpException` вокруг вызова. Методы `getJsonCode()` и `getJsonMessage()` возвращают
значения полей `code` и `message` JSON-ответа, а `getStatusCode()` возвращает HTTP-статус.
Метод `getMessage()` возвращает сообщение исключения в формате `код: сообщение`.

## Атрибут запроса после проверки

После успешной проверки middleware, `MaxAppRequest` и прямой вызов `MaxAppAuthenticator::authenticate()`
сохраняют объект `VerifiedInitData` в `$request->attributes` под ключом `max_app_auth`,
который задан константой `MaxAppAuthenticator::ATTRIBUTE`.

## Ошибки проверки

Все три способа используют `MaxSignValidator::validateAppData()`. Он проверяет подпись токеном выбранного бота,
срок действия подписи и модель данных запуска, включая пользователя и чат, если он передан.

По умолчанию допустимый возраст данных запуска берётся из `mini_app.init_data_max_age` в `config/max-bot.php`.
Значение задаётся в секундах и по умолчанию равно `86400` (сутки). Его можно переопределить каждым из трёх способов:

- В middleware передайте возраст вторым параметром, например `max.app.auth:123456,300`.
- В наследнике `MaxAppRequest` переопределите `getInitDataMaxAge()`. Форма применяет этот возраст при самостоятельной
  проверке данных запуска.
- При прямом вызове передайте `maxAge`, например `authenticate($request, maxAge: 300)`.

Если проверка не проходит, клиент получает HTTP 400 или 401 с JSON. Поле `code` содержит причину отказа.
Если данные запуска валидны, но у пользователя нет прав на действие, HTTP 403 возвращает приложение при проверке прав.

```json
{
    "code": "invalid_hash",
    "message": "Invalid MAX app signature."
}
```

| HTTP | `code`           | Причина                                                                  |
|------|------------------|--------------------------------------------------------------------------|
| 400  | `invalid_header` | Заголовок `X-Max-App-Auth` передан несколько раз                         |
| 400  | `invalid_data`   | Неверный формат, повтор параметра или отсутствие `auth_date` либо `hash` |
| 400  | `invalid_model`  | Данные запуска не соответствуют модели `InitData`                        |
| 401  | `invalid_header` | Заголовок `X-Max-App-Auth` отсутствует или пуст                          |
| 401  | `invalid_hash`   | Подпись не соответствует данным запуска и токену выбранного бота         |
| 401  | `data_expired`   | У `auth_date` неверный формат или срок действия данных истёк             |
