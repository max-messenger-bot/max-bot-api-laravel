<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Manual\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MaxMessenger\Bot\Exception\MaxApiException;
use MaxMessenger\Bot\Model\Enum\TextFormat;
use MaxMessenger\Bot\Model\Request\NewMessageBody;
use MaxMessenger\Laravel\Bot\BotDefinition;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Exceptions\UploaderNotInstalledException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Facades\MaxMultipartFormUploader;
use MaxMessenger\Laravel\Facades\MaxUploader;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;

use function app;
use function array_key_first;
use function array_keys;
use function back;
use function collect;
use function dirname;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_strlen;
use function rawurlencode;
use function redirect;
use function report;
use function view;

/**
 * Обрабатывает отправку сообщений из тестового мини-приложения.
 */
final readonly class SendMessageController
{
    public function __construct(
        private BotManagerService $bots,
    ) {}

    public function send(Request $request): RedirectResponse
    {
        $miniAppBots = $this->miniAppBots();
        $recipients = $this->recipients();
        $input = $request->validate([
            'add_mini_app_link' => ['sometimes', 'boolean'],
            'attachment' => ['sometimes', 'required', 'string', Rule::in(['none', 'chunked', 'multipart'])],
            'bot_id' => ['required', 'integer', Rule::in(array_keys($this->availableBots()))],
            'mini_app_bot_id' => [
                Rule::requiredIf($request->filled('mini_app_payload') && !$request->boolean('add_mini_app_link')),
                'nullable',
                'integer',
                Rule::in(array_keys($miniAppBots)),
            ],
            'mini_app_payload' => ['nullable', 'string', 'max:512', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'recipient_id' => ['required', 'integer', Rule::in(array_keys($recipients))],
            'text' => ['required', 'string', 'max:4000'],
            'format' => ['required', Rule::in(['plain', 'markdown', 'html'])],
        ], [
            'attachment' => 'Выбери способ прикрепления файла из списка.',
            'bot_id.required' => 'Выбери бота для отправки.',
            'bot_id.integer' => 'Выбери бота из списка.',
            'bot_id.in' => 'Выбери бота из списка.',
            'mini_app_bot_id.required' => 'Выбери бота, которому нужно передать данные запуска.',
            'mini_app_bot_id.integer' => 'Выбери бота для мини-приложения из списка.',
            'mini_app_bot_id.in' => 'Выбери бота для мини-приложения из списка.',
            'mini_app_payload.string' => 'Данные запуска должны быть строкой.',
            'mini_app_payload.max' => 'Данные запуска могут содержать до 512 символов.',
            'mini_app_payload.regex' => 'Для данных запуска допустимы латинские буквы, цифры, дефис и подчёркивание.',
            'recipient_id.required' => 'Выбери получателя.',
            'recipient_id.integer' => 'Выбери получателя из списка.',
            'recipient_id.in' => 'Выбери получателя из списка.',
            'text.required' => 'Введи текст сообщения.',
            'text.string' => 'Сообщение должно быть строкой.',
            'text.max' => 'В сообщении может быть до 4000 символов.',
            'format.required' => 'Выбери формат сообщения.',
            'format.in' => 'Выбери обычный текст, Markdown или HTML.',
        ]);

        $senderId = (int) $input['bot_id'];
        $miniAppBotId = isset($input['mini_app_bot_id']) ? (int) $input['mini_app_bot_id'] : null;
        $payload = $input['mini_app_payload'] ?? '';
        $payload = $payload === '' ? null : $payload;
        $text = $input['text'];

        if ($request->boolean('add_mini_app_link')) {
            $username = $miniAppBots[$miniAppBotId ?? $senderId]['username'] ?? null;
            if ($username === null) {
                throw ValidationException::withMessages([
                    'add_mini_app_link' => 'Выберите бота, для которого настроено мини-приложение.',
                ]);
            }

            $url = "https://max.ru/{$username}?startapp";
            if ($payload !== null) {
                $url .= '=' . rawurlencode($payload);
            }
            $text .= "\n\n" . $url;

            if (mb_strlen($text) > 4000) {
                throw ValidationException::withMessages([
                    'text' => 'Текст сообщения вместе со ссылкой должен содержать не больше 4000 символов.',
                ]);
            }
        }

        $format = $input['format'] === 'plain' ? null : TextFormat::from($input['format']);
        $message = new NewMessageBody($text, format: $format);
        if ($miniAppBotId !== null) {
            $username = $miniAppBots[$miniAppBotId]['username'];
            $message
                ->addInlineKeyboard()
                ->addOpenAppButton($username, $username, $miniAppBotId, $payload);
        }

        try {
            $api = Max::viaBot($senderId);
            $readme = dirname(__DIR__, 3) . '/README.md';
            $fileToken = match ($input['attachment'] ?? 'none') {
                'none' => null,
                'chunked' => MaxUploader::viaBot($senderId)->uploadFile($readme),
                'multipart' => MaxMultipartFormUploader::viaBot($senderId)->uploadFile($readme),
            };
            if ($fileToken !== null) {
                $message->addFileAttachment($fileToken);
            }

            $recipientId = (int) $input['recipient_id'];
            if ($recipients[$recipientId]['chat']) {
                $api->sendMessageToChat($recipientId, $message);
            } else {
                $api->sendMessageToUser($recipientId, $message);
            }
        } catch (UploaderNotInstalledException $exception) {
            return back()->withInput()->withErrors(['attachment' => $exception->getMessage()]);
        } catch (MaxApiException $exception) {
            report($exception);

            return back()->withInput()->withErrors(['send' => 'Не удалось отправить сообщение через MAX.']);
        }

        return redirect()->route('messages.index')->with('status', 'Сообщение отправлено.');
    }

    public function show(): View
    {
        view()->addNamespace('manual', dirname(__DIR__) . '/resources/views');
        $recipients = $this->recipients();

        return view('manual::messages', [
            'bots' => $this->availableBots(),
            'miniAppBots' => $this->miniAppBots(),
            'defaultBotId' => $this->bots->defaultId(),
            'recipients' => $recipients,
            'defaultRecipientId' => array_key_first($recipients),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function availableBots(): array
    {
        return collect($this->bots->definitions())
            ->filter(static fn(BotDefinition $bot): bool => $bot->hasToken())
            ->mapWithKeys(static fn(BotDefinition $bot): array => [$bot->id => $bot->name ?? (string) $bot->id])
            ->all();
    }

    /**
     * @return array<int, array{name: string, username: non-empty-string}>
     */
    private function miniAppBots(): array
    {
        $miniAppBots = [];
        foreach ($this->bots->definitions() as $bot) {
            /** @var mixed $username */
            $username = is_array($bot->params) ? ($bot->params['mini_app_username'] ?? null) : null;
            if (is_string($username) && $username !== '') {
                $miniAppBots[$bot->id] = ['name' => $bot->name ?? $username, 'username' => $username];
            }
        }

        return $miniAppBots;
    }

    /**
     * @return array<int, array{name: string, chat: bool, ...}>
     */
    private function recipients(): array
    {
        $configured = app(PackageConfig::class)->array('mini_app.recipients');
        if ($configured === null) {
            throw new ConfigurationException('max-bot.mini_app.recipients must be configured.');
        }

        $recipients = [];
        foreach ($configured as $id => $recipient) {
            if (
                !is_int($id)
                || !is_array($recipient)
                || !is_string($recipient['name'] ?? null)
                || !is_bool($recipient['chat'] ?? null)
            ) {
                throw new ConfigurationException('Each recipient must have an integer ID, a name and a chat flag.');
            }

            $recipients[$id] = $recipient;
        }

        return $recipients;
    }
}
