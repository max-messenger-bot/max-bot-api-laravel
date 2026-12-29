<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Notifications;

use Illuminate\Contracts\View\Factory as ViewFactory;
use MaxMessenger\Bot\Model\Enum\TextFormat;
use MaxMessenger\Bot\Model\Request\NewMessageBody;
use MaxMessenger\Laravel\Exceptions\MaxLogicException;

use function trim;

/**
 * Сообщение уведомления для канала `max`.
 *
 * Текст задаётся строками или шаблоном Blade. Для вложений и клавиатур требуется готовое тело сообщения SDK,
 * заданное через {@see body()}.
 */
final class MaxMessage
{
    private ?NewMessageBody $body = null;
    private ?int $botId = null;
    private ?int $chatId = null;
    private bool $disableLinkPreview = false;
    private ?TextFormat $format = null;
    private bool $notify = true;
    private string $text;
    private ?int $userId = null;
    /**
     * @var array{0: string, 1: array<string, mixed>}|null
     */
    private ?array $view = null;

    public function __construct(string $text = '')
    {
        $this->text = $text;
    }

    /**
     * Задаёт готовое тело сообщения SDK; текст, шаблон и формат сообщения при этом не используются.
     *
     * @return $this
     */
    public function body(NewMessageBody $body): self
    {
        $this->body = $body;

        return $this;
    }

    /**
     * Задаёт бота, от имени которого отправляется сообщение.
     *
     * @return $this
     */
    public function bot(int $id): self
    {
        $this->botId = $id;

        return $this;
    }

    /**
     * @return $this
     */
    public function disableLinkPreview(bool $disable = true): self
    {
        $this->disableLinkPreview = $disable;

        return $this;
    }

    /**
     * @return $this
     */
    public function format(TextFormat $format): self
    {
        $this->format = $format;

        return $this;
    }

    public function getBotId(): ?int
    {
        return $this->botId;
    }

    public function getChatId(): ?int
    {
        return $this->chatId;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    /**
     * @return $this
     */
    public function html(): self
    {
        return $this->format(TextFormat::Html);
    }

    public function isLinkPreviewDisabled(): bool
    {
        return $this->disableLinkPreview;
    }

    /**
     * Добавляет строку к тексту сообщения.
     *
     * @return $this
     */
    public function line(string $line = ''): self
    {
        $this->text .= ($this->text !== '' ? "\n" : '') . $line;

        return $this;
    }

    /**
     * @return $this
     */
    public function markdown(): self
    {
        return $this->format(TextFormat::Markdown);
    }

    /**
     * Отправляет сообщение без звука и уведомления.
     *
     * @return $this
     */
    public function silent(bool $silent = true): self
    {
        $this->notify = !$silent;

        return $this;
    }

    /**
     * Заменяет текст сообщения.
     *
     * @return $this
     */
    public function text(string $text): self
    {
        $this->text = $text;

        return $this;
    }

    /**
     * Отправляет сообщение в чат вместо получателя из уведомляемого объекта.
     *
     * @return $this
     */
    public function toChat(int $chatId): self
    {
        $this->chatId = $chatId;
        $this->userId = null;

        return $this;
    }

    public function toMessageBody(ViewFactory $views): NewMessageBody
    {
        if ($this->body !== null) {
            return $this->body;
        }

        $text = $this->view !== null
            ? trim($views->make($this->view[0], $this->view[1])->render())
            : $this->text;
        if ($text === '') {
            throw new MaxLogicException('The MAX notification message is empty.');
        }

        return new NewMessageBody($text, notify: $this->notify, format: $this->format);
    }

    /**
     * Отправляет сообщение пользователю вместо получателя из уведомляемого объекта.
     *
     * @return $this
     */
    public function toUser(int $userId): self
    {
        $this->userId = $userId;
        $this->chatId = null;

        return $this;
    }

    /**
     * Берёт текст сообщения из шаблона Blade.
     *
     * @param array<string, mixed> $data
     * @return $this
     */
    public function view(string $view, array $data = []): self
    {
        $this->view = [$view, $data];

        return $this;
    }
}
