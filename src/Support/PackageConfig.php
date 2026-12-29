<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Log\LogManager;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Services\SafeExceptionHandler;
use Psr\Log\LoggerInterface;

use function array_is_list;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;
use function trim;

/**
 * Типизированное чтение конфигурации `max-bot`.
 */
final class PackageConfig
{
    private ?LoggerInterface $logger = null;

    private ?SafeExceptionHandler $safeExceptionHandler = null;

    public function __construct(
        private readonly Repository $config,
        private readonly Container $container,
    ) {}

    /**
     * @param non-empty-string $key
     */
    public function array(string $key): ?array
    {
        /** @var mixed $value */
        $value = $this->config->get('max-bot.' . $key);
        if ($value !== null && !is_array($value)) {
            throw new ConfigurationException(sprintf('max-bot.%s must be an array or null.', $key));
        }

        return $value;
    }

    /**
     * @param non-empty-string $key
     */
    public function boolean(string $key): ?bool
    {
        /** @var mixed $value */
        $value = $this->config->get('max-bot.' . $key);
        if ($value !== null && !is_bool($value)) {
            throw new ConfigurationException(sprintf('max-bot.%s must be a boolean or null.', $key));
        }

        return $value;
    }

    /**
     * Возвращает логгер пакета, сохраняя экземпляр после первого обращения.
     */
    public function getLogger(): LoggerInterface
    {
        if ($this->logger !== null) {
            return $this->logger;
        }

        $channel = $this->string('logging.channel');

        return $this->logger = $channel !== null
            ? $this->container->make(LogManager::class)->channel($channel)
            : $this->container->make(LoggerInterface::class);
    }

    /**
     * @return SafeExceptionHandler Обработчик исключений, сохранённый после первого обращения.
     */
    public function getSafeExceptionHandler(): SafeExceptionHandler
    {
        return $this->safeExceptionHandler ??= $this->container->make(SafeExceptionHandler::class);
    }

    /**
     * @param non-empty-string $key
     */
    public function integer(string $key): ?int
    {
        /** @var mixed $value */
        $value = $this->config->get('max-bot.' . $key);
        if ($value !== null && !is_int($value)) {
            throw new ConfigurationException(sprintf('max-bot.%s must be an integer or null.', $key));
        }

        return $value;
    }

    /**
     * Читает целое число от нуля.
     *
     * @param non-empty-string $key Ключ внутри `max-bot`.
     * @return non-negative-int|null
     */
    public function nonNegativeInt(string $key): ?int
    {
        /** @var mixed $value */
        $value = $this->config->get('max-bot.' . $key);
        if ($value !== null && (!is_int($value) || $value < 0)) {
            throw new ConfigurationException(sprintf('max-bot.%s must be a non-negative integer or null.', $key));
        }

        return $value;
    }

    /**
     * Читает список целых чисел от нуля.
     *
     * @param non-empty-string $key Ключ внутри `max-bot`.
     * @return list<non-negative-int>|null
     */
    public function nonNegativeIntList(string $key): ?array
    {
        /** @var mixed $values */
        $values = $this->config->get('max-bot.' . $key);
        if ($values === null) {
            return null;
        }
        if (!is_array($values) || !array_is_list($values)) {
            throw new ConfigurationException(
                sprintf('max-bot.%s must be a list of non-negative integers or null.', $key),
            );
        }

        foreach ($values as $index => $value) {
            if (!is_int($value) || $value < 0) {
                throw new ConfigurationException(
                    sprintf('Element "%s" of max-bot.%s must be a non-negative integer.', $index, $key),
                );
            }
        }

        /** @var list<non-negative-int> $values */
        return $values;
    }

    /**
     * Читает целое число от единицы.
     *
     * @param non-empty-string $key Ключ внутри `max-bot`.
     * @return positive-int|null
     */
    public function positiveInt(string $key): ?int
    {
        /** @var mixed $value */
        $value = $this->config->get('max-bot.' . $key);
        if ($value !== null && (!is_int($value) || $value < 1)) {
            throw new ConfigurationException(sprintf('max-bot.%s must be a positive integer or null.', $key));
        }

        return $value;
    }

    /**
     * Читает список целых чисел от единицы.
     *
     * @param non-empty-string $key Ключ внутри `max-bot`.
     * @return list<positive-int>|null
     */
    public function positiveIntList(string $key): ?array
    {
        /** @var mixed $values */
        $values = $this->config->get('max-bot.' . $key);
        if ($values === null) {
            return null;
        }
        if (!is_array($values) || !array_is_list($values)) {
            throw new ConfigurationException(
                sprintf('max-bot.%s must be a list of positive integers or null.', $key),
            );
        }

        foreach ($values as $index => $value) {
            if (!is_int($value) || $value < 1) {
                throw new ConfigurationException(
                    sprintf('Element "%s" of max-bot.%s must be a positive integer.', $index, $key),
                );
            }
        }

        /** @var list<positive-int> $values */
        return $values;
    }

    /**
     * @param non-empty-string $key Ключ внутри `max-bot` или полный ключ при `$fullKey = true`.
     */
    public function string(string $key, bool $fullKey = false): ?string
    {
        $key = $fullKey ? $key : 'max-bot.' . $key;
        /** @var mixed $value */
        $value = $this->config->get($key);
        if ($value !== null && !is_string($value)) {
            throw new ConfigurationException(sprintf('%s must be a string or null.', $key));
        }

        return $value;
    }

    /**
     * @param non-empty-string $key
     * @return string[]|null
     */
    public function strings(string $key): ?array
    {
        $values = $this->array($key);
        if ($values === null) {
            return null;
        }

        foreach ($values as $index => $value) {
            if (!is_string($value)) {
                throw new ConfigurationException(
                    sprintf('Element "%s" of max-bot.%s must be a string.', $index, $key),
                );
            }
        }

        /** @var string[] $values */
        return $values;
    }

    /**
     * @return string Префикс маршрута Webhook без крайних косых черт.
     */
    public function webhookPath(): string
    {
        $path = $this->string('webhook.path');

        return $path === null || $path === '' ? 'max/webhook' : trim($path, '/');
    }
}
