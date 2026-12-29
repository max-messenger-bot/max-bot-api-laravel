<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Modules\HttpLogging;

use MaxMessenger\Bot\Contract\Http\HttpClientInterface;
use MaxMessenger\Bot\Contract\Http\HttpRequestInterface;
use MaxMessenger\Bot\Contract\Http\HttpResponseInterface;
use MaxMessenger\Laravel\Support\PackageConfig;
use Throwable;

use function is_string;
use function mb_strlen;
use function mb_substr;
use function str_contains;
use function str_repeat;
use function strcasecmp;

/**
 * Записывает каждую попытку HTTP-запроса и её результат в отдельный файл.
 *
 * Настройка логирования осуществляется через {@see LoggingApiClientConfigurator}.
 */
final class LoggingHttpClient implements HttpClientInterface
{
    use WritesHttpLogFiles;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly PackageConfig $packageConfig,
        private readonly string $directory,
        private readonly int $botId,
        private readonly bool $logRequestBody = true,
    ) {}

    public function request(HttpRequestInterface $request): HttpResponseInterface
    {
        try {
            $response = $this->client->request($request);
        } catch (Throwable $exception) {
            $this->log($request, $exception);

            throw $exception;
        }

        $this->log($request, $response);

        return $response;
    }

    private function log(HttpRequestInterface $request, HttpResponseInterface|Throwable $result): void
    {
        try {
            $body = $request->getBody();
            if ($body === null) {
                $content = '[NO BODY]';
            } elseif (str_contains($request->getUrl(), '/subscriptions')) {
                $content = '[SUBSCRIPTION BODY OMITTED]';
            } elseif (!$this->logRequestBody || !is_string($content = $body->getBody())) {
                $content = '[BODY OMITTED]';
            }

            $headers = $request->getHeaders();
            if ($body !== null) {
                $headers['Content-Type'] = $body->getContentType();
            }
            $requestData = $request->getMethod() . ' ' . $request->getUrl() . "\n";
            foreach ($headers as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0 && mb_strlen($value, 'UTF-8') > 4) {
                    $value = '***' . mb_substr($value, -4, encoding: 'UTF-8');
                }
                $requestData .= $name . ': ' . $value . "\n";
            }
            $data = $requestData . "\n" . $content . "\n" . str_repeat('=', 80) . "\n";

            if ($result instanceof Throwable) {
                $data .= (string) $result . "\n";
            } else {
                $data .= 'HTTP ' . $result->getHttpCode() . "\n";
                $headers = $result->getHeaders();
                $contentType = $result->getContentType();
                if ($contentType !== null && $result->getFirstHeader('Content-Type') === null) {
                    $headers['Content-Type'] = [$contentType];
                }
                foreach ($headers as $name => $values) {
                    foreach ($values as $value) {
                        $data .= $name . ': ' . $value . "\n";
                    }
                }
                $data .= "\n" . $result->getBody();
            }

            $this->writeLogFile($this->directory, $this->botId, $data);
        } catch (Throwable $exception) {
            $this->packageConfig->getSafeExceptionHandler()->report($exception);
        }
    }
}
