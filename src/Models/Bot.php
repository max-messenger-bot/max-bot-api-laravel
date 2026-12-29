<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Models;

use Illuminate\Database\Eloquent\Model;
use JsonException;
use MaxMessenger\Laravel\Bot\BotDefinition;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Support\PackageConfig;
use UnexpectedValueException;

use function app;
use function array_key_exists;
use function count;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Бот, хранящийся в базе данных.
 *
 * Первичный ключ — идентификатор бота в МАКС. Токен и секретное слово шифруются ключом приложения.
 *
 * @property int $id Идентификатор бота в МАКС.
 * @property string|null $name Название бота для людей.
 * @property string|null $token Токен доступа к API; `null` отключает бота.
 * @property string|null $secret Секретное слово Webhook.
 * @property string|null $handlers Обработчики через `|`; пустая строка — пустой список, `null` — из конфигурации.
 * @property array<string|null>|null $commands Команды (имя => описание); `null` — общий список из конфигурации.
 * @property string|null $types Типы событий через `|`; пустая строка — все события, `null` — из конфигурации.
 * @property mixed $params Дополнительные параметры бота.
 */
class Bot extends Model
{
    public const LIST_SEPARATOR = '|';

    public $incrementing = false;
    /**
     * @var array<string, string>
     */
    protected $casts = [
        'id' => 'integer',
        'token' => 'encrypted',
        'secret' => 'encrypted',
        'params' => 'json',
    ];
    protected $fillable = ['id', 'name', 'token', 'secret', 'handlers', 'commands', 'types', 'params'];
    protected $hidden = ['token', 'secret'];
    private ?PackageConfig $packageConfig = null;

    public function getConnectionName(): ?string
    {
        return $this->getPackageConfig()->string('database.connection') ?? parent::getConnectionName();
    }

    public function getTable(): string
    {
        return ($this->getPackageConfig()->string('database.table_prefix') ?? '') . 'max_bots';
    }

    public function toBotDefinition(): BotDefinition
    {
        return new BotDefinition(
            id: $this->id,
            token: $this->token,
            secret: $this->secret,
            name: $this->name,
            handlers: self::parseList($this->handlers),
            commands: $this->commands,
            types: self::parseList($this->types),
            params: $this->params,
        );
    }

    /**
     * @return array<string|null>|null
     */
    protected function getCommandsAttribute(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new ConfigurationException('The stored commands must be a JSON string or null.');
        }

        try {
            $entries = json_decode($value, depth: 3, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConfigurationException('The commands contain invalid JSON.', previous: $exception);
        }
        if (!is_array($entries)) {
            throw new ConfigurationException('The commands must be a JSON array.');
        }

        $commands = [];
        /** @var mixed $entry */
        foreach ($entries as $entry) {
            if (!is_array($entry) || count($entry) < 1 || count($entry) > 2) {
                throw new ConfigurationException(
                    'Each command must be an array with a name and optional description.',
                );
            }

            $name = $entry[0];
            if (!is_int($name) && (!is_string($name) || trim($name) === '')) {
                throw new ConfigurationException('The command name must be an integer or a non-blank string.');
            }

            $description = $entry[1] ?? null;
            if ($description !== null && !is_string($description)) {
                throw new ConfigurationException(
                    sprintf('The description for command "%s" must be a string or null.', $name),
                );
            }
            if (array_key_exists($name, $commands)) {
                throw new ConfigurationException(sprintf('The command "%s" is duplicated.', $name));
            }

            $commands[$name] = $description === '' ? null : $description;
        }

        return $commands;
    }

    /**
     * @param mixed $value `null` или массив с именами команд в ключах и описаниями либо `null` в значениях.
     */
    protected function setCommandsAttribute(mixed $value): void
    {
        if ($value === null) {
            $this->attributes['commands'] = null;

            return;
        }
        if (!is_array($value)) {
            throw new UnexpectedValueException('The commands must be an array or null.');
        }

        $entries = [];
        /** @var mixed $description */
        foreach ($value as $name => $description) {
            if (is_string($name) && trim($name) === '') {
                throw new UnexpectedValueException('The command name must not be blank.');
            }

            if ($description !== null && !is_string($description)) {
                throw new UnexpectedValueException(
                    sprintf('The description for command "%s" must be a string or null.', $name),
                );
            }

            $entries[] = $description === null || $description === '' ? [$name] : [$name, $description];
        }
        $this->attributes['commands'] = json_encode($entries, JSON_THROW_ON_ERROR);
    }

    private function getPackageConfig(): PackageConfig
    {
        return $this->packageConfig ??= app(PackageConfig::class);
    }

    /**
     * @return list<string>|null
     */
    private static function parseList(?string $value): ?array
    {
        return match ($value) {
            null => null,
            '' => [],
            default => explode(self::LIST_SEPARATOR, $value),
        };
    }
}
