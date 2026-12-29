<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Bot;

use MaxMessenger\Bot\Model\Enum\UpdateType;
use MaxMessenger\Laravel\Exceptions\MaxLogicException;
use SensitiveParameter;
use SensitiveParameterValue;

use function sprintf;

/**
 * Описание бота с идентификатором в МАКС, названием, токеном и секретным словом Webhook.
 *
 * Идентификатор используется для выбора бота в коде, командах и адресе Webhook.
 */
final readonly class BotDefinition
{
    /**
     * @var non-empty-string|null Название бота для людей.
     */
    public ?string $name;
    /**
     * @var SensitiveParameterValue<non-empty-string>|null Секретное слово Webhook.
     */
    private ?SensitiveParameterValue $secret;
    /**
     * @var SensitiveParameterValue<non-empty-string>|null Токен доступа.
     */
    private ?SensitiveParameterValue $token;

    /**
     * Пустые строки в необязательных параметрах равносильны `null`.
     *
     * @param int $id Идентификатор бота в МАКС.
     * @param string|null $token Токен доступа к API; `null` отключает бота.
     * @param string|null $secret Секретное слово Webhook; без него Webhook бота запрещён.
     * @param string|null $name Название бота для людей.
     * @param string[]|null $handlers Идентификаторы обработчиков в контейнере; `null` — общий список из конфигурации.
     * @param array<string|null>|null $commands Команды (имя => описание); `null` — общий список из конфигурации.
     * @param array<UpdateType|string>|null $types Типы событий;
     *     `null` — глобальное значение, `[]` — все события.
     * @param mixed $params Дополнительные параметры бота.
     */
    public function __construct(
        public int $id,
        #[SensitiveParameter]
        ?string $token,
        #[SensitiveParameter]
        ?string $secret = null,
        ?string $name = null,
        public ?array $handlers = null,
        public ?array $commands = null,
        public ?array $types = null,
        public mixed $params = null,
    ) {
        $this->token = $token !== null && $token !== '' ? new SensitiveParameterValue($token) : null;
        $this->secret = $secret !== null && $secret !== '' ? new SensitiveParameterValue($secret) : null;
        $this->name = $name !== null && $name !== '' ? $name : null;
    }

    /**
     * @return non-empty-string Секретное слово Webhook.
     */
    public function getSecret(): string
    {
        return $this->secret?->getValue()
            ?? throw new MaxLogicException(sprintf('Bot %d: the Webhook secret is empty.', $this->id));
    }

    /**
     * @return non-empty-string Токен доступа к API.
     */
    public function getToken(): string
    {
        return $this->token?->getValue()
            ?? throw new MaxLogicException(sprintf('Bot %d: the access token is empty.', $this->id));
    }

    /**
     * @return bool `true`, если задано секретное слово Webhook.
     */
    public function hasSecret(): bool
    {
        return $this->secret !== null;
    }

    /**
     * @return bool `true`, если задан токен доступа к API.
     */
    public function hasToken(): bool
    {
        return $this->token !== null;
    }
}
