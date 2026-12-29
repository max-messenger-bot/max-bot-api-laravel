# Загрузка файлов

Пакет предоставляет два фасада: `MaxUploader` для загрузчика по фрагментам и `MaxMultipartFormUploader` для
загрузки одним запросом. Оба используют ботов и параметры API из настроек Laravel-интеграции.

## Установка загрузчика

Загрузчик `max-messenger-bot/max-bot-uploader-php` подключён как dev-зависимость.
Для использования в приложении вам нужно установить его явно:

```bash
composer require max-messenger-bot/max-bot-uploader-php:"*"
```

`*` допускает любую версию загрузчика. Composer выбирает версию с учётом требований к PHP, SDK для МАКС и остальным
зависимостям приложения.

Если пакет загрузчика не установлен, обращение к его сервису вызывает
`MaxMessenger\Laravel\Exceptions\UploaderNotInstalledException` с командой установки.

## Загрузка по фрагментам

Фасад `MaxUploader` предоставляет методы `MaxMessenger\Uploader\MaxUploader`. Загрузчик отправляет данные по
фрагментам и поддерживает возобновление передачи из источника, допускающего перемотку.

## Загрузка одним запросом

Фасад `MaxMultipartFormUploader` предоставляет методы `MaxMessenger\Uploader\MaxMultipartFormUploader`.
Загрузчик отправляет данные одним запросом в формате `multipart/form-data`.

## Примеры загрузки

Все примеры ниже подходят для обоих загрузчиков. Для загрузки по фрагментам вы можете получить экземпляр
через `MaxUploader::viaBot()`. Для загрузки одним запросом используется `MaxMultipartFormUploader::viaBot()`.

```php
use MaxMessenger\Laravel\Facades\MaxMultipartFormUploader;
use MaxMessenger\Laravel\Facades\MaxUploader;

$uploader = MaxUploader::viaBot();
// Одним запросом: $uploader = MaxMultipartFormUploader::viaBot();
```

Методы `uploadImage()`, `uploadAudio()`, `uploadVideo()` и `uploadFile()` возвращают токен вложения для сообщения SDK.

### По пути к файлу

Строковый аргумент задаёт путь к файлу. Имя при загрузке берётся из этого пути.

```php
$imageToken = $uploader->uploadImage('/path/to/image.jpg');
$audioToken = $uploader->uploadAudio('/path/to/audio.mp3');
$videoToken = $uploader->uploadVideo('/path/to/video.mp4');
$fileToken = $uploader->uploadFile('/path/to/report.pdf');
```

### Из памяти

Если содержимое уже находится в строке, вы можете передать его через `StringContent`. В примере `$imageBytes`,
`$audioBytes` и `$videoBytes` содержат байты соответствующих медиафайлов. Второй аргумент задаёт имя при загрузке.

```php
use MaxMessenger\Uploader\Content\StringContent;

$imageToken = $uploader->uploadImage(new StringContent($imageBytes, 'image.jpg'));
$audioToken = $uploader->uploadAudio(new StringContent($audioBytes, 'audio.mp3'));
$videoToken = $uploader->uploadVideo(new StringContent($videoBytes, 'video.mp4'));
$fileToken = $uploader->uploadFile(new StringContent('Содержимое отчёта', 'report.txt'));
```

### Из ресурса потока

Для открытого на чтение PHP-ресурса, например полученного через `fopen()`, вы можете использовать `StreamContent`.
Для неперематываемого потока вам нужно передать его размер в байтах третьим аргументом `size`.

```php
use MaxMessenger\Uploader\Content\StreamContent;

$imageToken = $uploader->uploadImage(new StreamContent($imageStream, 'image.jpg'));
$audioToken = $uploader->uploadAudio(new StreamContent($audioStream, 'audio.mp3'));
$videoToken = $uploader->uploadVideo(new StreamContent($videoStream, 'video.mp4', size: $videoSize));
$fileToken = $uploader->uploadFile(new StreamContent($fileStream, 'report.pdf'));
```

### С указанием имени

Чтобы задать отдельное имя при загрузке файла с диска, вы можете передать `FileContent` с аргументом `postName`.

```php
use MaxMessenger\Uploader\Content\FileContent;

$imageToken = $uploader->uploadImage(new FileContent('/path/to/image.jpg', postName: 'Обложка.jpg'));
$audioToken = $uploader->uploadAudio(new FileContent('/path/to/audio.mp3', postName: 'Запись.mp3'));
$videoToken = $uploader->uploadVideo(new FileContent('/path/to/video.mp4', postName: 'Презентация.mp4'));
$fileToken = $uploader->uploadFile(new FileContent('/path/to/report.pdf', postName: 'Отчёт.pdf'));
```

## Выбор бота

У обоих фасадов `viaBot()` возвращает загрузчик текущего бота по умолчанию, а `viaBot($id)` — указанного бота.
Бот по умолчанию общий с `Max`: `Max::setDefaultBot($id)` меняет его и для API-вызовов, и для обоих загрузчиков.
`Max::setDefaultBot(null)` возвращает выбор из конфигурации. Явный `viaBot($id)` не меняет бота по умолчанию.
Выбор бота и настройки загрузчиков сбрасываются при завершении запроса или задания очереди. В пределах этого цикла
загрузчик каждого API-клиента используется повторно.

Вместо фасадов вы можете внедрить `MaxMessenger\Laravel\Services\MaxUploaderService` для загрузки по фрагментам
или `MaxMessenger\Laravel\Services\MaxMultipartFormUploaderService` для загрузки одним запросом.

## Настройка загрузки по фрагментам

Настройки можно задать на экземпляре, полученном через `MaxUploader::viaBot()` или `MaxUploader::viaBot($id)`.

| Метод                                               | Назначение                                                                          |
|-----------------------------------------------------|-------------------------------------------------------------------------------------|
| `setFragmentLength($bytes)`                         | Предел размера фрагмента в байтах. По умолчанию: `PHP_INT_MAX`.                     |
| `setSmartResume($enabled)`                          | `true` для сверки смещения с сервером при возобновлении. По умолчанию: `true`.      |
| `setUploadEndpoint($endpoint, $startFromBeginning)` | Адрес загрузки и режим `$startFromBeginning`. По умолчанию: `true`.                 |
| `setRetryAttempts($count)`                          | Число повторных попыток. По умолчанию: `100`.                                       |
| `setTimeout($ms)`                                   | Таймаут запроса передачи в миллисекундах. По умолчанию: `0`.                        |
| `setLowSpeedLimit($bytesPerSecond)`                 | Минимальная скорость передачи в байтах в секунду. По умолчанию: `1`.                |
| `setLowSpeedTime($seconds)`                         | Допустимое время передачи со скоростью ниже предела в секундах. По умолчанию: `10`. |
| `setProgressCallback($callback)`                    | Обработчик прогресса с аргументом `Progress`.                                       |
| `setEventCallback($callback)`                       | Обработчик событий с аргументом `UploadEventType`.                                  |

Размер фрагмента может быть увеличен с учётом размера файла, лимита запросов и выравнивания границ фрагментов.
Если в `setUploadEndpoint()` передать `null`, загрузчик запросит новый адрес. Значение `0` в `setRetryAttempts()`
отключает повторы, а в `setTimeout()` снимает ограничение по времени. Параметр `$startFromBeginning` применяется,
когда включена сверка смещения и задан адрес загрузки. Значение `true` начинает передачу с нуля.
Значение `null` отключает контроль низкой скорости или соответствующий обработчик. При использовании `PsrHttpClient`
таймаут задаётся в настройках HTTP-клиента, а параметры контроля низкой скорости загрузчика пропускаются.

В примере для бота `654321` задан размер фрагмента 4 МиБ, таймаут 30 секунд и до трёх повторных попыток. Laravel
записывает события и число переданных байт в журнал.

```php
use MaxMessenger\Laravel\Facades\MaxUploader;
use MaxMessenger\Uploader\DTO\Progress;
use MaxMessenger\Uploader\DTO\UploadEventType;

$uploader = MaxUploader::viaBot(654321)
    ->setFragmentLength(4 * 1024 * 1024)
    ->setTimeout(30_000)
    ->setRetryAttempts(3)
    ->setLowSpeedLimit(100 * 1024)
    ->setLowSpeedTime(10)
    ->setEventCallback(static function (UploadEventType $event): void {
        logger()->debug('Событие загрузки', ['event' => $event->name]);
    })
    ->setProgressCallback(static function (Progress $progress): void {
        logger()->debug('Прогресс загрузки', [
            'sent' => $progress->fragmentOffset + $progress->bytesSent,
            'total' => $progress->size,
        ]);
    });

$videoToken = $uploader->uploadVideo('/path/to/video.mp4');
```

Если передача прервалась по таймауту, вы можете повторно передать тот же файл с последним адресом загрузки. Для этого
вам нужно включить `setSmartResume(true)` и передать `startFromBeginning: false` при установке адреса.

```php
use MaxMessenger\Bot\HttpClient\Exception\TimeoutException;
use MaxMessenger\Laravel\Facades\MaxUploader;

$path = '/path/to/video.mp4';
$uploader = MaxUploader::viaBot(654321)->setSmartResume(true)->setRetryAttempts(0);

try {
    $videoToken = $uploader->setTimeout(30_000)->uploadVideo($path);
} catch (TimeoutException $exception) {
    $endpoint = $uploader->getLastUploadEndpoint();
    if ($endpoint === null) {
        throw $exception;
    }

    $videoToken = $uploader->setTimeout(60_000)
        ->setUploadEndpoint($endpoint, startFromBeginning: false)
        ->uploadVideo($path);
}
```

## Сброс настроек загрузчика

Настройки экземпляра загрузчика сохраняются до конца запроса или задания очереди.
Метод `reset($id)` удаляет из кеша загрузчик указанного бота, а `reset()` — текущего бота по умолчанию.
Он доступен у обоих сервисов и фасадов. При следующем обращении создаётся загрузчик с исходными настройками;
API-клиент и выбор бота по умолчанию сохраняются.
Например, после изменения настроек экземпляра вы можете вернуть исходный загрузчик выбранного бота:

```php
use MaxMessenger\Laravel\Facades\MaxUploader;

MaxUploader::reset(654321);
```

## Тестирование без передачи файлов

Для тестов обоих загрузчиков подходит `Max::fake()`: он подменяет API и транспорт передачи файлов.
В тесте Laravel-приложения вы можете задать ответ API с адресом загрузки и ответ сервера загрузки:

```php
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Facades\MaxMultipartFormUploader;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Uploader\Content\StringContent;

$fake = Max::fake([
    'POST /uploads' => FakeResponse::fromArray(['url' => 'https://upload.example.test/image']),
    'POST /image' => FakeResponse::fromArray(['photos' => ['1' => ['token' => 'fake-image-token']]]),
]);

$token = MaxMultipartFormUploader::uploadImage(new StringContent('image content', 'image.jpg'));

$this->assertSame('fake-image-token', $token);
$fake->assertSent('POST /uploads');
$fake->assertSent('POST /image');
$fake->assertSentCount(2);
```

### Ответы сервера и ограничения подмены

Так же проверяется `MaxUploader::uploadImage()`. Для проверки ошибок вам нужно задать соответствующий код HTTP
через `FakeResponse::fromArray($data, $status)`. Ответ сервера зависит от метода загрузки: для изображений
это JSON с `photos`, для обычных файлов — JSON с токеном файла; при загрузке аудио и видео multipart-загрузчик
ожидает `<retval>1</retval>`, а загрузчик по фрагментам — диапазон вида `0-12/13`.
Такие текстовые ответы вы можете задать через `FakeResponse::fromResponse()` и `HttpResponse` из SDK.
Фейк записывает метод, путь и идентификатор бота, но не читает поток файла: эти тесты проверяют вызовы и обработку
ответов, а не передачу байтов или прогресс загрузки. Для проверки содержимого запроса вам нужно подменить
`HttpClientInterface` через `ApiClientConfiguratorInterface::configureConfig()` и
`MaxApiConfig::setHttpClientForUploader()`.

---

[Список документации](README.md) · [Главная страница](../README.md)
