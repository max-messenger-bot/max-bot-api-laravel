@extends('manual::layouts.max-ui', [
    'page' => 'messages',
    'title' => 'Отправка сообщения',
    'props' => [
        'action' => route('messages.send', absolute: false),
        'csrfToken' => csrf_token(),
        'status' => session('status'),
        'errors' => $errors->getBag('default')->messages(),
        'options' => [
            'recipient_id' => collect($recipients)->map(static fn ($recipient, $id) => [
                'value' => (string) $id,
                'label' => $recipient['name'],
            ])->values()->all(),
            'bot_id' => collect($bots)->map(static fn ($name, $id) => [
                'value' => (string) $id,
                'label' => $name,
            ])->values()->all(),
            'mini_app_bot_id' => collect($miniAppBots)->map(static fn ($bot, $id) => [
                'value' => (string) $id,
                'label' => $bot['name'] . ' (' . $bot['username'] . ')',
            ])->values()->all(),
        ],
        'values' => [
            'recipient_id' => old('recipient_id', $defaultRecipientId),
            'bot_id' => old('bot_id', $defaultBotId),
            'text' => old('text'),
            'format' => old('format', 'plain'),
            'attachment' => old('attachment', 'none'),
            'mini_app_bot_id' => old('mini_app_bot_id'),
            'mini_app_payload' => old('mini_app_payload'),
            'add_mini_app_link' => old('add_mini_app_link') === '1',
        ],
    ],
])
