<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Dotenv\Exception\ExceptionInterface;
use MaxMessenger\Laravel\Modules\HttpLogging\LoggingWebhookMiddleware;
use MaxMessenger\Laravel\Tests\Manual\HandlerConfigurators\EchoHandler;
use MaxMessenger\Laravel\Tests\Manual\Providers\UpdateLoggingServiceProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

$envPath = __DIR__ . '/.env';

if (!is_file($envPath)) {
    fwrite(STDERR, "Создайте и настройте файл {$envPath} по разделу «Ручная проверка пакета» в docs/Testing.md.\n");
    exit(1);
}

$packagePath = dirname(__DIR__, 2);
$autoloadPath = $packagePath . '/vendor/autoload.php';

if (is_file($autoloadPath)) {
    require $autoloadPath;
}

if (!class_exists(Dotenv::class)) {
    fwrite(STDERR, "Установите зависимости разработки командой composer install из корня репозитория.\n");
    exit(1);
}

try {
    $env = Dotenv::createArrayBacked(__DIR__)->load();
} catch (ExceptionInterface) {
    fwrite(STDERR, "Не удалось загрузить {$envPath}. Проверьте доступ к файлу и формат переменных.\n");
    exit(1);
}

$laravelPath = $env['LARAVEL_PATH'] ?? null;

if ($laravelPath === null || trim($laravelPath) === '') {
    fwrite(STDERR, "Укажите LARAVEL_PATH в файле {$envPath}.\n");
    exit(1);
}

$isAbsolute = DIRECTORY_SEPARATOR === '\\'
    ? preg_match('~^(?:[a-z]:/|//[^/]+/[^/]+)~i', str_replace('\\', '/', $laravelPath)) === 1
    : str_starts_with($laravelPath, '/');

if (!$isAbsolute) {
    fwrite(STDERR, "LARAVEL_PATH должен содержать абсолютный путь.\n");
    exit(1);
}

if (!is_file($laravelPath . '/composer.json')
    || !is_file($laravelPath . '/artisan')
    || !is_file($laravelPath . '/bootstrap/app.php')
    || !is_file($laravelPath . '/vendor/autoload.php')
) {
    fwrite(STDERR, "LARAVEL_PATH должен указывать на корень установленного Laravel-приложения.\n");
    exit(1);
}

$botCountValue = $env['BOT_COUNT'] ?? null;
$botCount = (int) $botCountValue;

if ((string) $botCount !== $botCountValue || $botCount < 1) {
    fwrite(STDERR, "BOT_COUNT должен быть положительным целым числом.\n");
    exit(1);
}

$appEnvPath = $laravelPath . '/.env';

try {
    $appEnv = is_file($appEnvPath) ? Dotenv::createArrayBacked($laravelPath)->load() : [];
} catch (ExceptionInterface) {
    fwrite(STDERR, "Не удалось загрузить {$appEnvPath}. Проверьте доступ к файлу и формат переменных.\n");
    exit(1);
}

$missingAppEnv = array_diff_key([
    'MAX_BOT_WEBHOOK_ENABLED' => 'true',
    'MAX_BOT_WEBHOOK_LOG_ENABLED' => 'false',
    'MAX_BOT_MINI_APP_PATH' => 'test-app',
], $appEnv);

if (!array_key_exists('MAX_BOT_SECRET', $appEnv)) {
    $missingAppEnv['MAX_BOT_SECRET'] = bin2hex(random_bytes(16));
}

$bots = [];

for ($index = 0; $index < $botCount; $index++) {
    $prefix = 'BOT_' . ($index + 1) . '_';
    $bot = [];

    foreach (['ID', 'NAME', 'MINI_APP_USERNAME'] as $field) {
        $key = $prefix . $field;

        $value = $env[$key] ?? null;

        if ($value === null) {
            fwrite(STDERR, "Укажите {$key} в файле {$envPath}.\n");
            exit(1);
        }

        $bot[strtolower($field)] = $value;
    }

    $botId = (int) $bot['id'];

    if ((string) $botId !== $bot['id'] || $botId < 0) {
        fwrite(STDERR, "{$prefix}ID должен быть целым неотрицательным числом.\n");
        exit(1);
    }

    $tokenKey = "MAX_BOT_{$botId}_TOKEN";
    if (!array_key_exists($tokenKey, $appEnv)) {
        $token = $env[$prefix . 'TOKEN'] ?? null;

        if ($token === null) {
            fwrite(STDERR, "Укажите {$prefix}TOKEN в файле {$envPath}.\n");
            exit(1);
        }

        $missingAppEnv[$tokenKey] = $token;
    }

    $bots[] = [
        'id' => $botId,
        'name' => $bot['name'],
        'token_key' => $tokenKey,
        'mini_app_username' => $bot['mini_app_username'],
    ];
}

$miniAppAuthBotId = null;
if (isset($env['MINI_APP_AUTH_BOT_ID'])) {
    $botIdValue = $env['MINI_APP_AUTH_BOT_ID'];
    $miniAppAuthBotId = (int) $botIdValue;
    if ((string) $miniAppAuthBotId !== $botIdValue || !in_array($miniAppAuthBotId, array_column($bots, 'id'), true)) {
        fwrite(STDERR, "MINI_APP_AUTH_BOT_ID должен совпадать с одним из BOT_n_ID в файле {$envPath}.\n");
        exit(1);
    }
}

$recipientCountValue = $env['RECIPIENT_COUNT'] ?? '0';
$recipientCount = (int) $recipientCountValue;
if ((string) $recipientCount !== $recipientCountValue || $recipientCount < 0) {
    fwrite(STDERR, "RECIPIENT_COUNT должен быть целым неотрицательным числом.\n");
    exit(1);
}

$recipientsConfig = "        'recipients' => [\n";
for ($index = 1; $index <= $recipientCount; $index++) {
    $prefix = "RECIPIENT_{$index}_";
    $idValue = $env[$prefix . 'ID'] ?? null;
    $id = (int) $idValue;
    $name = $env[$prefix . 'NAME'] ?? null;
    $chat = $env[$prefix . 'CHAT'] ?? 'false';

    if ((string) $id !== $idValue) {
        fwrite(STDERR, "{$prefix}ID должен быть целым числом.\n");
        exit(1);
    }
    if ($name === null || $name === '') {
        fwrite(STDERR, "Укажите {$prefix}NAME в файле {$envPath}.\n");
        exit(1);
    }
    if (!in_array($chat, ['true', 'false'], true)) {
        fwrite(STDERR, "{$prefix}CHAT должен быть true или false.\n");
        exit(1);
    }

    $recipientsConfig .= "            {$id} => ['name' => " . var_export($name, true) . ", 'chat' => {$chat}],\n";
}
$recipientsConfig .= "        ],\n";

$composer = (new ExecutableFinder())->find('composer');

if ($composer === null) {
    fwrite(STDERR, "Добавьте Composer в PATH.\n");
    exit(1);
}

$packageName = 'max-messenger-bot/max-bot-api-laravel';
$packageVersion = 'dev-main';
$composerPath = $laravelPath . '/composer.json';
$configPath = $laravelPath . '/config/max-bot.php';
$webRoutesPath = $laravelPath . '/routes/web.php';
$artisan = [PHP_BINARY, 'artisan', '--no-interaction'];

try {
    $webRoutes = file_get_contents($webRoutesPath);
    if ($webRoutes === false) {
        throw new RuntimeException("Не удалось прочитать {$webRoutesPath}.");
    }

    $composerJson = file_get_contents($composerPath);
    if ($composerJson === false) {
        throw new RuntimeException("Не удалось прочитать {$composerPath}.");
    }

    $manifest = json_decode($composerJson, flags: JSON_THROW_ON_ERROR);
    if (!$manifest instanceof stdClass) {
        throw new RuntimeException("Файл {$composerPath} должен содержать объект JSON.");
    }

    $autoload = $manifest->autoload ?? new stdClass();
    if (!$autoload instanceof stdClass) {
        throw new RuntimeException("Раздел autoload в {$composerPath} должен быть объектом JSON.");
    }

    $psr4 = $autoload->{'psr-4'} ?? new stdClass();
    if (!$psr4 instanceof stdClass) {
        throw new RuntimeException("Раздел autoload.psr-4 в {$composerPath} должен быть объектом JSON.");
    }

    $manualNamespace = 'MaxMessenger\\Laravel\\Tests\\Manual\\';
    $psr4->{$manualNamespace} = __DIR__ . '/';
    $autoload->{'psr-4'} = $psr4;
    $manifest->autoload = $autoload;

    $repositories = $manifest->repositories ?? [];
    if (!is_array($repositories) && !$repositories instanceof stdClass) {
        throw new RuntimeException("Раздел repositories в {$composerPath} должен быть массивом или объектом JSON.");
    }

    $repositories = array_filter(
        (array) $repositories,
        static fn(mixed $repository): bool
            => !(
                $repository instanceof stdClass
                && ($repository->type ?? null) === 'path'
                && ($repository->options ?? null) instanceof stdClass
                && ($repository->options->versions ?? null) instanceof stdClass
                && isset($repository->options->versions->{$packageName})
            ),
    );
    $manifest->repositories = is_array($manifest->repositories ?? [])
        ? array_values($repositories)
        : (object) $repositories;

    file_put_contents($composerPath, json_encode(
        $manifest,
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ) . "\n");

    $repository = json_encode([
        'type' => 'path',
        'url' => $packagePath,
        'options' => [
            'symlink' => true,
            'versions' => [$packageName => $packageVersion],
        ],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    runInstallCommand([
        PHP_BINARY,
        $composer,
        'config',
        '--no-interaction',
        'repositories.max-bot-api-laravel-local',
        $repository,
    ], $laravelPath);
    runInstallCommand([
        PHP_BINARY,
        $composer,
        'require',
        '--no-interaction',
        '--with-dependencies',
        "{$packageName}:{$packageVersion}",
    ], $laravelPath);

    runInstallCommand([...$artisan, 'vendor:publish', '--tag=max-bot-config', '--force'], $laravelPath);

    $config = file_get_contents($configPath);
    if ($config === false) {
        throw new RuntimeException("Не удалось прочитать опубликованный конфиг {$configPath}.");
    }

    $default = $bots[0]['id'];
    $botsConfig = "    'bots' => [\n";
    foreach ($bots as $bot) {
        $name = var_export($bot['name'], true);
        $miniAppUsername = var_export($bot['mini_app_username'], true);
        $botsConfig .= "        [\n"
            . "            'id' => {$bot['id']},\n"
            . "            'name' => {$name},\n"
            . "            'token' => env('{$bot['token_key']}'),\n"
            . "            'secret' => env('MAX_BOT_SECRET'),\n"
            . "            'params' => ['mini_app_username' => {$miniAppUsername}],\n"
            . "        ],\n";
    }
    $botsConfig .= '    ],';

    $config = str_replace(
        "    | ID бота в МАКС из MAX_BOT_ID, который используется, когда ID не передан\n"
        . '    | явно. Если MAX_BOT_ID не задан, используется 0.',
        '    | ID первого бота из tests/Manual/.env используется, когда ID не передан явно.',
        $config,
    );
    $config = preg_replace_callback(
        "~^    'default' => [^\r\n]+|^    'bots' => \[\R.*?^    \],~ms",
        static fn(array $match): string
            => str_starts_with($match[0], "    'default'")
            ? "    'default' => {$default},"
            : $botsConfig,
        $config,
        count: $replaced,
    );

    if ($config === null || $replaced !== 2) {
        throw new RuntimeException("Не удалось заменить настройки ботов в {$configPath}.");
    }

    $config = str_replace(
        "\n    // 'handlers' => [],\n",
        "\n    'handlers' => [\n        " . EchoHandler::class . "::class,\n    ],\n",
        $config,
    );

    $config = strtr($config, [
        '            // ' . LoggingWebhookMiddleware::class . '::class,'
            => '            ' . LoggingWebhookMiddleware::class . '::class,',
        <<<'PHP'
                    // 'http_logging' => [
                    //     'api_log_enabled' => env('MAX_BOT_API_LOG_ENABLED', false),
                    //     'webhook_log_enabled' => env('MAX_BOT_WEBHOOK_LOG_ENABLED', false),
                    // ],
            PHP => <<<'PHP'
                    'http_logging' => [
                        // 'api_log_enabled' => env('MAX_BOT_API_LOG_ENABLED', false),
                        'webhook_log_enabled' => env('MAX_BOT_WEBHOOK_LOG_ENABLED', false),
                    ],
            PHP,
    ]);

    $config = str_replace(
        "\n    'events' => false,\n",
        "\n    'events' => true,\n",
        $config,
    );

    $config = str_replace(
        "\n    'mini_app' => [\n",
        "\n    'mini_app' => [\n        'path' => env('MAX_BOT_MINI_APP_PATH'),\n"
        . "        'auth_bot_id' => " . var_export($miniAppAuthBotId, true) . ",\n"
        . $recipientsConfig,
        $config,
    );

    if ($missingAppEnv !== []) {
        $envEntries = "\n";
        foreach ($missingAppEnv as $key => $value) {
            $quoted = addcslashes($value, "\\\"\$\r\n");
            $envEntries .= "{$key}=\"{$quoted}\"\n";
        }
        if (file_put_contents($appEnvPath, $envEntries, FILE_APPEND) !== strlen($envEntries)) {
            throw new RuntimeException("Не удалось записать настройки в {$appEnvPath}.");
        }
    }

    if (file_put_contents($configPath, $config) !== strlen($config)) {
        throw new RuntimeException("Не удалось записать настройки в {$configPath}.");
    }

    registerUpdateLoggingProvider($laravelPath);

    $routesInclude = "require __DIR__ . '/../vendor/{$packageName}/tests/Manual/routes/web.php';";
    if (!str_contains($webRoutes, $routesInclude)) {
        $phpOpenTag = str_ends_with(rtrim($webRoutes), '?>') ? '<?php ' : '';
        $addition = "\n{$phpOpenTag}{$routesInclude}\n";
        if (file_put_contents($webRoutesPath, $addition, FILE_APPEND) === false) {
            throw new RuntimeException("Не удалось подключить тестовые маршруты в {$webRoutesPath}.");
        }
    }

    runInstallCommand([...$artisan, 'config:clear'], $laravelPath);
    runInstallCommand([...$artisan, 'route:clear'], $laravelPath);
    runInstallCommand([...$artisan, 'migrate', '--force'], $laravelPath);
} catch (JsonException|RuntimeException $exception) {
    fwrite(STDERR, "Установка прервана. {$exception->getMessage()}\n");
    exit(1);
}

fwrite(STDOUT, "Пакет установлен в {$laravelPath}.\n");

function registerUpdateLoggingProvider(string $laravelPath): void
{
    $path = $laravelPath . '/bootstrap/providers.php';
    $pattern = '~^return \[~m';
    $indent = '    ';
    if (!is_file($path)) {
        $path = $laravelPath . '/config/app.php';
        $pattern = "~^    'providers'\s*=>\s*(?:[^\r\n]+->merge\()?\[~m";
        $indent = '        ';
    }

    $providers = file_get_contents($path);
    if ($providers === false) {
        throw new RuntimeException("Не удалось прочитать {$path}.");
    }

    $provider = '\\' . UpdateLoggingServiceProvider::class . '::class,';
    if (str_contains($providers, $provider)) {
        return;
    }

    $updated = preg_replace_callback(
        $pattern,
        static fn(array $match): string => $match[0] . "\n{$indent}{$provider}",
        $providers,
        limit: 1,
        count: $replaced,
    );

    if ($updated === null || $replaced !== 1 || file_put_contents($path, $updated) === false) {
        throw new RuntimeException("Не удалось зарегистрировать слушатель событий МАКС в {$path}.");
    }
}

/**
 * @param list<string> $command
 */
function runInstallCommand(array $command, string $directory): void
{
    $process = new Process($command, $directory, timeout: null);
    $process->mustRun(static function (string $type, string $output): void {
        fwrite($type === Process::ERR ? STDERR : STDOUT, $output);
    });
}
