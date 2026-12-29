<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Foundation\Application;
use MaxMessenger\Laravel\Console\Concerns\ChecksPollingAvailability;
use MaxMessenger\Laravel\Console\Concerns\ReportsUpdateProcessing;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Console\Concerns\ResolvesUpdateTypes;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function array_values;
use function is_executable;
use function is_file;
use function is_string;
use function json_encode;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function rtrim;
use function sprintf;
use function strlen;
use function strstr;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;
use const PHP_URL_PATH;

/**
 * Передаёт события Long Polling HTTP-обработчику приложения через php-cgi.
 */
final class PollingToWebhookCommand extends Command
{
    use ChecksPollingAvailability;
    use ReportsUpdateProcessing;
    use ResolvesBots;
    use ResolvesUpdateTypes;

    protected $description = 'Передавать события Long Polling в Webhook приложения через php-cgi';
    protected $signature = 'max:polling-to-webhook
        {bot? : ID бота в МАКС}';

    public function handle(BotManagerService $manager, PackageConfig $config, Application $app): never
    {
        if (!($config->boolean('webhook.enabled') ?? false)) {
            throw new RuntimeException('Включите max-bot.webhook.enabled для приёма событий.');
        }
        $bin = $config->string('polling.php_cgi')
            ?? (new ExecutableFinder())->find('php-cgi');
        if (!is_string($bin) || $bin === '') {
            throw new RuntimeException('php-cgi не найден. Укажите путь в max-bot.polling.php_cgi.');
        }
        if (!is_executable($bin)) {
            throw new RuntimeException(sprintf('php-cgi недоступен для запуска: %s', $bin));
        }
        $args = array_values($config->strings('polling.php_cgi_args') ?? []);
        $script = $app->publicPath('index.php');
        if (!is_file($script)) {
            throw new RuntimeException(sprintf('Не найден HTTP-обработчик: %s', $script));
        }

        $definition = $this->selectBot($manager);
        if (!$definition->hasSecret()) {
            throw new RuntimeException(sprintf('У бота "%s" не задано секретное слово Webhook.', $definition->id));
        }
        $secret = $definition->getSecret();
        $url = $manager->webhookUrl($definition->id);
        $request = Request::create($url, 'POST');
        $appUrl = $config->string('app.url', true);
        $basePath = $appUrl === null ? null : parse_url($appUrl, PHP_URL_PATH);
        if ($basePath === false) {
            throw new ConfigurationException('app.url must be a valid URL.');
        }
        $scriptName = rtrim(rawurldecode($basePath ?? ''), '/') . '/index.php';
        $env = [
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => $request->getRequestUri(),
            'QUERY_STRING' => $request->getQueryString() ?? '',
            'DOCUMENT_ROOT' => $app->publicPath(),
            'SCRIPT_FILENAME' => $script,
            'SCRIPT_NAME' => $scriptName,
            'PHP_SELF' => $scriptName,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_NAME' => $request->getHost(),
            'SERVER_PORT' => (string) $request->getPort(),
            'REQUEST_SCHEME' => $request->getScheme(),
            'HTTPS' => $request->isSecure() ? 'on' : 'off',
            'REMOTE_ADDR' => '127.0.0.1',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_HOST' => $request->getHttpHost(),
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_MAX_BOT_API_SECRET' => $secret,
        ];

        $api = $manager->api($definition->id);
        $types = $this->resolveUpdateTypes($definition, $config);
        $this->assertPollingAvailable($api, $definition->id);
        $this->components->info(sprintf('Бот "%s": Long Polling → %s. Ctrl+C для остановки.', $definition->id, $url));

        $marker = null;
        while (true) {
            $list = $api->getUpdates(limit: 1, marker: $marker, types: $types);
            foreach ($list->getUpdates() as $update) {
                $startedAt = $this->reportUpdateStarted($update);
                $status = null;
                try {
                    $body = json_encode($update->getRawData(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $command = [$bin, '-d', 'html_errors=0', ...$args, $script];
                    $processEnv = $env + ['CONTENT_LENGTH' => (string) strlen($body)];
                    $process = new Process($command, $app->basePath(), $processEnv, $body, 60);
                    try {
                        $exitCode = $process->run();
                    } catch (ProcessTimedOutException) {
                        $exitCode = null;
                    }
                    $output = $process->getOutput();
                    $stdout = rtrim($output, "\r\n");
                    $stderr = rtrim($process->getErrorOutput(), " \t\r\n");
                    $this->newLine();
                    $this->line('<fg=bright-blue>-----BEGIN STDOUT-----</>');
                    if ($stdout !== '') {
                        $this->output->writeln($stdout, OutputInterface::OUTPUT_RAW);
                    }
                    if ($stderr !== '') {
                        $this->line('<fg=bright-blue>-----BEGIN STDERR-----</>');
                        $this->output->writeln($stderr, OutputInterface::OUTPUT_RAW);
                    }
                    $this->line('<fg=bright-blue>-----END OUTPUT-----</>');
                    if ($exitCode === null) {
                        $this->reportCgiError('php-cgi превысил таймаут выполнения.');

                        continue;
                    }
                    if ($exitCode !== 0) {
                        $this->reportCgiError(sprintf('php-cgi завершился с кодом %d.', $exitCode));

                        continue;
                    }
                    $headers = strstr($output, "\r\n\r\n", true);
                    if ($headers === false) {
                        $this->reportCgiError('php-cgi не вернул корректный HTTP-ответ.');

                        continue;
                    }
                    $status = preg_match('/^Status:\s*(\d+)/im', $headers, $matches) === 1 ? (int) $matches[1] : 200;
                    if ($status !== 200) {
                        $this->reportCgiError(sprintf('Webhook вернул HTTP %d.', $status));
                    }
                } finally {
                    $this->reportUpdateFinished($startedAt, $status);
                    $this->newLine();
                }
            }
            $marker = $list->getMarker() ?? $marker;
        }
    }

    private function reportCgiError(string $message): void
    {
        $this->line('  <error> ERROR </error>  ' . $message);
    }
}
