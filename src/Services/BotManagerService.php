<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Services;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use MaxMessenger\Bot\Exception\MaxBot\HandlerConfigurationException;
use MaxMessenger\Bot\MaxApiClient;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Bot\MaxBot;
use MaxMessenger\Bot\Support\MaxSignValidator;
use MaxMessenger\Laravel\Bot\BotDefinition;
use MaxMessenger\Laravel\Bot\BotRepositoryInterface;
use MaxMessenger\Laravel\Contracts\ApiClientConfiguratorInterface;
use MaxMessenger\Laravel\Exceptions\BotNotFoundException;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Support\Testing\MaxFake;

use function array_values;
use function is_object;
use function is_string;
use function rtrim;
use function sprintf;

/**
 * Менеджер ботов.
 */
final class BotManagerService
{
    /**
     * Список имён классов, идентификаторов сервисов или готовых конфигураторов новых клиентов API.
     *
     * @var array<ApiClientConfiguratorInterface|string>|null
     */
    public ?array $apiClientConfigurators = null;
    /**
     * @var array<int, MaxApiClient>
     */
    private array $apiClients = [];
    /**
     * @var array<int, MaxBot>
     */
    private array $bots = [];

    private int|false|null $defaultId = null;

    public function __construct(
        private readonly Container $container,
        private readonly PackageConfig $config,
        private readonly BotRepositoryInterface $repository,
    ) {}

    /**
     * @param int|null $id Идентификатор бота в МАКС или `null` для бота по умолчанию.
     * @throws BotNotFoundException Если токен бота не найден или бот по умолчанию нельзя определить.
     */
    public function api(?int $id = null): MaxApiClient
    {
        $id ??= $this->defaultId();

        return $this->apiClients[$id] ??= $this->makeApiClient($id);
    }

    /**
     * @param int|null $id Идентификатор бота в МАКС или `null` для бота по умолчанию.
     * @return MaxBot Настроенный бот с зарегистрированными обработчиками.
     * @throws BotNotFoundException Если бот не найден или бот по умолчанию не задан.
     */
    public function bot(?int $id = null): MaxBot
    {
        $id ??= $this->defaultId();

        return $this->bots[$id] ??= $this->makeBot($this->definition($id));
    }

    /**
     * @throws BotNotFoundException Если бот по умолчанию не задан.
     */
    public function defaultId(): int
    {
        $this->defaultId ??= $this->config->integer('default') ?? false;

        return $this->defaultId !== false
            ? $this->defaultId
            : throw BotNotFoundException::defaultNotResolved();
    }

    /**
     * @param int|null $id Идентификатор бота в МАКС или `null` для бота по умолчанию.
     * @throws BotNotFoundException Если бот не найден или бот по умолчанию нельзя определить.
     */
    public function definition(?int $id = null): BotDefinition
    {
        $id ??= $this->defaultId();

        return $this->repository->find($id) ?? throw BotNotFoundException::forId($id);
    }

    /**
     * @return list<BotDefinition>
     */
    public function definitions(): array
    {
        return $this->repository->all();
    }

    /**
     * Включает подмену API для тестов: запросы всех ботов записываются и не уходят в сеть.
     *
     * @param array<string, FakeResponse> $responses Ответы по шаблонам запросов (см. {@see MaxFake}).
     */
    public function fake(array $responses = []): MaxFake
    {
        $fake = new MaxFake($responses);
        $this->apiClientConfigurators = [$fake];
        $this->apiClients = [];
        $this->bots = [];

        return $fake;
    }

    public function find(int $id): ?BotDefinition
    {
        return $this->repository->find($id);
    }

    /**
     * Возвращает идентификаторы обработчиков в порядке регистрации.
     *
     * @param BotDefinition $definition Настройки бота, для которого выбираются обработчики.
     * @return list<string>
     */
    public function handlersFor(BotDefinition $definition): array
    {
        return [
            ...array_values($this->config->strings('global_handlers') ?? []),
            ...array_values($definition->handlers ?? $this->config->strings('handlers') ?? []),
        ];
    }

    /**
     * Создаёт валидатор подписей с токеном выбранного бота.
     *
     * @param int|null $id Идентификатор бота в МАКС или `null` для бота по умолчанию.
     * @throws BotNotFoundException Если токен бота не найден или бот по умолчанию нельзя определить.
     */
    public function makeSignValidator(?int $id = null): MaxSignValidator
    {
        $id ??= $this->defaultId();
        $token = $this->repository->getToken($id) ?? throw BotNotFoundException::forId($id);

        return new MaxSignValidator($token);
    }

    /**
     * @param int|false|null $id Идентификатор бота в МАКС. `false` отключает выбор, `null` сбрасывает кеш.
     */
    public function setDefaultId(int|false|null $id): void
    {
        $this->defaultId = $id;
    }

    /**
     * Возвращает адрес Webhook бота: общий адрес с идентификатором бота.
     *
     * Общий адрес — `max-bot.webhook.url`, а если он не задан — `app.url` и `max-bot.webhook.path`.
     *
     * @param int|null $id Идентификатор бота в МАКС или `null` для бота по умолчанию.
     * @return non-empty-string
     * @throws BotNotFoundException Если идентификатор не передан и бот по умолчанию не задан.
     */
    public function webhookUrl(?int $id = null): string
    {
        $id ??= $this->defaultId();

        $base = $this->config->string('webhook.url');
        if ($base === null) {
            $path = $this->config->webhookPath();
            $appUrl = $this->config->string('app.url', true);
            if ($appUrl !== null) {
                $base = rtrim($appUrl, '/') . '/' . $path;
            } else {
                $base = $this->container->make(UrlGenerator::class)->to($path);
            }
        }

        return rtrim($base, '/') . '/' . $id;
    }

    private function applyApiConfig(MaxApiConfig $apiConfig): void
    {
        /** @var non-empty-string|null $caPath */
        $caPath = $this->config->string('api.ca_path');
        if ($caPath !== null) {
            $apiConfig->setCaCertificatePath($caPath);
        }
        /** @var non-empty-string|null $caDir */
        $caDir = $this->config->string('api.ca_dir');
        if ($caDir !== null) {
            $apiConfig->setCaCertificateDir($caDir);
        }
        $apiConfig->setVerifySslCertificate($this->config->boolean('api.verify_ssl') ?? true);

        $connectTimeout = $this->config->nonNegativeInt('api.connect_timeout');
        if ($connectTimeout !== null) {
            $apiConfig->setConnectTimeout($connectTimeout);
        }
        $timeout = $this->config->nonNegativeInt('api.timeout');
        if ($timeout !== null) {
            $apiConfig->setTimeout($timeout);
        }

        $retryAttempts = $this->config->positiveIntList('api.retry_attempts');
        if ($retryAttempts !== null) {
            $apiConfig->setRetryAttempts($retryAttempts);
        }
        $apiConfig->setPostRetryAttempts($this->config->positiveIntList('api.post_retry_attempts'));
        $apiConfig->setAttachmentRetryAttempts($this->config->positiveIntList('api.attachment_retry_attempts'));
    }

    private function makeApiClient(int $id): MaxApiClient
    {
        $configurators = $this->resolveApiClientConfigurators();

        $apiConfig = $this->makeApiConfig($id);
        foreach ($configurators as $configurator) {
            $configurator->configureConfig($apiConfig, $id);
        }

        $apiClient = new MaxApiClient($apiConfig);
        foreach ($configurators as $configurator) {
            $configurator->configureClient($apiClient, $id);
        }

        return $apiClient;
    }

    private function makeApiConfig(int $id): MaxApiConfig
    {
        $token = $this->repository->getToken($id) ?? throw BotNotFoundException::forId($id);
        /** @var non-empty-string $baseUrl */
        $baseUrl = $this->config->string('api.base_url') ?? MaxApiConfig::BASE_URL;
        $useRussianCertificates = $this->config->boolean('api.russian_ca') ?? false;

        $apiConfig = new MaxApiConfig($token, $useRussianCertificates, $baseUrl);
        $this->applyApiConfig($apiConfig);

        return $apiConfig;
    }

    private function makeBot(BotDefinition $definition): MaxBot
    {
        $bot = new MaxBot($this->api($definition->id));

        foreach ($this->handlersFor($definition) as $handlerId) {
            /** @var mixed $handler */
            $handler = $this->container->make($handlerId, [
                'botId' => $definition->id,
                'botParams' => $definition->params,
            ]);
            if (!is_object($handler)) {
                throw new ConfigurationException(sprintf('Bot handler "%s" must resolve to an object.', $handlerId));
            }
            try {
                $bot->registerHandlers($handler);
            } catch (HandlerConfigurationException $exception) {
                throw new ConfigurationException(
                    sprintf('MAX bot %d, handler "%s": %s', $definition->id, $handlerId, $exception->getMessage()),
                    previous: $exception,
                );
            }
        }

        return $bot;
    }

    /**
     * @return list<ApiClientConfiguratorInterface>
     */
    private function resolveApiClientConfigurators(): array
    {
        $configurators = $this->apiClientConfigurators ?? $this->config->strings('api.configurators') ?? [];

        $resolved = [];
        foreach ($configurators as $index => $configurator) {
            /** @var mixed $instance */
            $instance = is_string($configurator) ? $this->container->make($configurator) : $configurator;
            if (!$instance instanceof ApiClientConfiguratorInterface) {
                throw new ConfigurationException(sprintf(
                    'max-bot.api.configurators "%s" must resolve to %s.',
                    is_string($configurator) ? $configurator : $index,
                    ApiClientConfiguratorInterface::class,
                ));
            }
            $resolved[] = $instance;
        }

        return $resolved;
    }
}
