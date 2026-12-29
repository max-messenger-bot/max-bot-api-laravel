# Боты МАКС для Laravel

[![Latest Version](https://img.shields.io/packagist/v/max-messenger-bot/max-bot-api-laravel)](https://packagist.org/packages/max-messenger-bot/max-bot-api-laravel)
[![PHP Version](https://img.shields.io/packagist/dependency-v/max-messenger-bot/max-bot-api-laravel/php)](https://packagist.org/packages/max-messenger-bot/max-bot-api-laravel)
[![License](https://img.shields.io/packagist/l/max-messenger-bot/max-bot-api-laravel)](LICENSE)

Интеграция [PHP SDK для API МАКС](https://github.com/max-messenger-bot/max-bot-api-php) с Laravel 10–13:
поддержка нескольких ботов, приём Webhook, Long Polling, обработка событий через очередь, команды artisan,
канал уведомлений и подмена API для тестов.

> [!CAUTION]
> Пакет в разработке. Буду рад обратной связи и предложениям по улучшению.
> Написать мне можно по контактам ниже.

> [!WARNING]
> По поводу ошибок в пакете, пожалуйста обращайтесь ко мне напрямую:
>   - МАКС: [Евгений](https://max.ru/u/f9LHodD0cOID7ezkLpMv_5wNX9YmRCmk-0bp4q1uWCRtrdClF9F21Buxhyk)
>   - Telegram: [mj4444ru](https://t.me/mj4444ru)

## Основные возможности

- Несколько ботов с настройками в конфигурации или базе данных.
- Доступ к API через фасад `Max` или внедрение сервиса с выбором бота для каждого вызова.
- Получение событий через Webhook или Long Polling, обработка сразу или через очередь Laravel.
- Обработчики с атрибутами SDK, внедрением зависимостей и доступом к параметрам текущего бота.
- Интеграция с событиями Laravel.
- Загрузка файлов.
- Команды artisan для проверки ботов, токенов, команд и подписок на Webhook.
- Подмена API и транспорта загрузки файлов в тестах с проверкой отправленных запросов.
- Настройка API-клиентов через конфигураторы и поддержка долгоживущих процессов, включая Octane.

[Список дополнительных модулей](#дополнительные-модули).

## Быстрый старт

Для работы с пакетом вам нужно использовать PHP 8.2+ и Laravel 10.17+, 11, 12 или 13.

### Установка и настройка

```sh
composer require max-messenger-bot/max-bot-api-laravel
php artisan vendor:publish --tag=max-bot-config
```

Минимальная настройка одного бота в `.env`:

```dotenv
MAX_BOT_ID=123456
MAX_BOT_TOKEN=токен-бота
```

Для получения событий через Webhook вам нужно дополнительно задать секрет и включить маршрут:

```dotenv
MAX_BOT_SECRET=секретное_слово
MAX_BOT_WEBHOOK_ENABLED=true
```

> [!WARNING]
> Если в системном хранилище нет корневого сертификата Минцифры, вам нужно задать `MAX_BOT_RUSSIAN_CA=true` в `.env`
> или установить `api.russian_ca` в `true` в `config/max-bot.php`. Так пакет подключит сертификаты из SDK.
>
> Подробнее о настройке и проверке подключения — в разделе [«Сертификаты TLS для API МАКС»](docs/TlsCertificates.md).

Настройки описаны в разделе [«Настройка ботов»](docs/BotConfiguration.md),
остальные разделы — в [документации](docs/README.md).

### Пример отправки сообщения

После того как пользователь запустит бота, вы можете отправить ему личное сообщение:

```php
use MaxMessenger\Laravel\Facades\Max;

Max::sendMessageToUser($userId, 'Привет!');
Max::viaBot(123456)->sendMessageToUser($userId, 'Привет от бота 123456!');
```

Первый вызов использует бота по умолчанию, второй явно выбирает бота с идентификатором `123456`.

### Пример обработчика событий бота

В `app/Max/BotHandler.php` вы можете разместить обработчик, который приветствует пользователя при нажатии
«Начать» и отвечает на команду `/help`:

```php
<?php

declare(strict_types=1);

namespace App\Max;

use MaxMessenger\Bot\MaxBot\Attribute\OnBotStarted;
use MaxMessenger\Bot\MaxBot\Attribute\OnCommand;
use MaxMessenger\Bot\MaxBot\Event\BotStartedEvent;
use MaxMessenger\Bot\MaxBot\Event\MessageCreatedEvent;
use MaxMessenger\Bot\Model\Enum\TextFormat;
use MaxMessenger\Bot\Model\Request\NewMessageBody;

final class BotHandler
{
    #[OnCommand('help')]
    public function help(MessageCreatedEvent $event): void
    {
        $event->reply(new NewMessageBody(
            "<b>Это демонстрационный бот на Laravel.</b>\n"
            . "Он показывает, как получать события МАКС и отвечать на них.",
            format: TextFormat::Html,
        ));
    }

    #[OnBotStarted]
    public function start(BotStartedEvent $event): void
    {
        $event->sendMessageToChat('Привет! Для справки отправьте /help.');
    }
}
```

Чтобы подключить обработчик, вам нужно добавить его в общий список `handlers` файла `config/max-bot.php`:

```php
'handlers' => [App\Max\BotHandler::class],
```

### Получение событий

Для получения событий через Long Polling вам нужно запустить команду:

```sh
php artisan max:poll
```

Для проверки обработчика вам нужно отправить боту `/help`: в ответ придёт справка из обработчика.
Настройка Webhook и очереди описана в разделе [«Начало работы»](docs/GettingStarted.md).

## Дополнительные модули

- [Журнал обновлений](docs/Modules/UpdateLog.md) — сохранение входящих событий в БД с очисткой по сроку хранения.
- [Логирование HTTP](docs/Modules/HttpLogging.md) — запись исходящих запросов и ответов API в файлы для отладки.

## Документация

- [Начало работы](docs/GettingStarted.md)
- [Список документации](docs/README.md)
- [Настройка ботов](docs/BotConfiguration.md)
- [Обработчики событий](docs/ProcessingEvents.md)
- [Модули](docs/Modules/README.md)
- [Получение событий](docs/ProcessingUpdates.md)
- [Команды artisan](docs/Tools.md)
- [Загрузка файлов](docs/UploadingFiles.md)
- [Отправка сообщений](docs/SendingMessages.md)
- [Настройка API-клиента](docs/ApiClientConfiguration.md)
- [Сертификаты TLS для API МАКС](docs/TlsCertificates.md)
- [Уведомления](docs/Notifications.md)
- [Тестирование](docs/Testing.md)
- [Octane и долгоживущие процессы](docs/LongRunningWorkers.md)
- [История изменений](CHANGELOG.md)

Модели запросов, клавиатуры и методы API описаны в
[документации PHP SDK](https://github.com/max-messenger-bot/max-bot-api-php).
