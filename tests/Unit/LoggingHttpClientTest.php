<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use MaxMessenger\Bot\Contract\Http\BodyInterface;
use MaxMessenger\Bot\Contract\Http\HttpClientInterface;
use MaxMessenger\Bot\Contract\Http\StreamInterface;
use MaxMessenger\Bot\HttpClient\Body\StringBody;
use MaxMessenger\Bot\HttpClient\HttpRequest;
use MaxMessenger\Bot\HttpClient\HttpResponse;
use MaxMessenger\Bot\MaxApiConfig;
use MaxMessenger\Laravel\Modules\HttpLogging\LoggingApiClientConfigurator;
use MaxMessenger\Laravel\Modules\HttpLogging\LoggingHttpClient;
use MaxMessenger\Laravel\Support\PackageConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameterValue;

use function basename;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function mkdir;
use function random_int;
use function rmdir;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;

final class LoggingHttpClientTest extends TestCase
{
    private Container $container;
    private string $directory;

    public function testAuthorizationIsMaskedWithoutChangingTheRequest(): void
    {
        foreach (['Authorization', 'authorization', 'AUTHORIZATION'] as $name) {
            $request = new HttpRequest(
                'GET',
                'https://example.com/me',
                [$name => 'request-secret', 'X-Test' => 'request'],
                accessToken: $name === 'Authorization' ? new SensitiveParameterValue('request-secret') : null,
            );
            $response = new HttpResponse(200, headers: ['X-Test' => ['response']]);
            $client = self::createMock(HttpClientInterface::class);
            $client->expects(self::once())->method('request')->with(self::identicalTo($request))->willReturnCallback(
                static function (HttpRequest $sent) use ($name, $response): HttpResponse {
                    self::assertSame('request-secret', $sent->getHeaders()[$name]);

                    return $response;
                },
            );

            $logging = new LoggingHttpClient($client, $this->packageConfig(), $this->directory, 100);
            self::assertSame($response, $logging->request($request));
            self::assertSame('request-secret', $request->getHeaders()[$name]);
        }

        $files = $this->files();
        self::assertCount(3, $files);
        foreach ($files as $file) {
            $data = file_get_contents($file);
            self::assertIsString($data);
            self::assertStringNotContainsString('request-secret', $data);
            self::assertMatchesRegularExpression('/(?i:Authorization): \\*{3}cret\\n/', $data);
            self::assertStringContainsString("X-Test: request\n", $data);
            self::assertStringContainsString("X-Test: response\n", $data);
        }
    }

    public function testAuthorizationMaskingStartsAtFiveCharacters(): void
    {
        foreach (['a', 'abcd', 'abcde'] as $token) {
            $request = new HttpRequest('GET', 'https://example.com/me', ['Authorization' => $token]);
            $client = self::createStub(HttpClientInterface::class);
            $client->method('request')->willReturn(new HttpResponse(200));

            (new LoggingHttpClient($client, $this->packageConfig(), $this->directory, 100))->request($request);
            self::assertSame($token, $request->getHeaders()['Authorization']);
        }

        $files = $this->files();
        self::assertCount(3, $files);
        $logs = '';
        foreach ($files as $file) {
            $data = file_get_contents($file);
            self::assertIsString($data);
            $logs .= $data;
        }
        self::assertStringContainsString("Authorization: a\n", $logs);
        self::assertStringContainsString("Authorization: abcd\n", $logs);
        self::assertStringContainsString("Authorization: ***bcde\n", $logs);
    }

    public function testConfiguratorLeavesTransportsUnchangedWhenLoggingIsDisabled(): void
    {
        mkdir($this->directory);
        $app = self::createMock(Application::class);
        $app->expects(self::never())->method('storagePath');
        $config = new MaxApiConfig();
        $client = self::createStub(HttpClientInterface::class);
        $config->setHttpClient($client);
        $config->setHttpClientForUpdates($client);
        $config->setHttpClientForUploader($client);

        (new LoggingApiClientConfigurator($app, $this->packageConfig(false)))->configureConfig($config, 100);

        self::assertSame($client, $config->getHttpClient());
        self::assertSame($client, $config->getHttpClientForUpdates());
        self::assertSame($client, $config->getHttpClientForUploader());
    }

    public function testConfiguratorPreservesNullUpdatesClient(): void
    {
        $app = self::createStub(Application::class);
        $app->method('storagePath')->willReturn($this->directory);
        $config = new MaxApiConfig();
        $client = self::createMock(HttpClientInterface::class);
        $client->expects(self::once())->method('request')->willReturn(new HttpResponse(200));
        $config->setHttpClient($client);
        self::assertNull($config->getHttpClientForUpdates());

        (new LoggingApiClientConfigurator($app, $this->packageConfig()))->configureConfig($config, 100);

        self::assertNull($config->getHttpClientForUpdates());
        self::assertInstanceOf(LoggingHttpClient::class, $config->getHttpClient());
        $config->getHttpClient()->request(new HttpRequest('GET', 'https://example.com'));
        self::assertCount(1, $this->files());
    }

    public function testConfiguratorWrapsAllTransports(): void
    {
        $app = self::createMock(Application::class);
        $app->expects(self::once())->method('storagePath')->with('max/logs/api')->willReturn($this->directory);
        $config = new MaxApiConfig();
        $main = self::createMock(HttpClientInterface::class);
        $updates = self::createMock(HttpClientInterface::class);
        $uploader = self::createMock(HttpClientInterface::class);
        foreach ([$main, $updates, $uploader] as $client) {
            $client->expects(self::once())->method('request')->willReturn(new HttpResponse(200));
        }
        $config->setHttpClient($main);
        $config->setHttpClientForUpdates($updates);
        $config->setHttpClientForUploader($uploader);

        (new LoggingApiClientConfigurator($app, $this->packageConfig()))->configureConfig($config, 100);

        $request = new HttpRequest('GET', 'https://example.com');
        $config->getHttpClient()->request($request);
        $config->getHttpClientForUpdates()?->request($request);
        $config->getHttpClientForUploader()->request($request);
        self::assertCount(3, $this->files());
    }

    public function testEachHttpResponseIsLoggedWithItsRequest(): void
    {
        $request = new HttpRequest(
            'POST',
            'https://example.com/messages?user_id=1',
            ['X-Test' => 'request'],
            body: new StringBody('{"text":"test"}', 'application/json'),
        );
        $client = self::createMock(HttpClientInterface::class);
        $response = new HttpResponse(503, 'application/json', '{"error":"unavailable"}', ['X-Test' => ['response']]);
        $client->expects(self::exactly(2))->method('request')->with($request)->willReturn($response);
        $logging = new LoggingHttpClient($client, $this->packageConfig(), $this->directory, 100);

        self::assertSame($response, $logging->request($request));
        self::assertSame($response, $logging->request($request));

        $files = $this->files();
        self::assertCount(2, $files);
        foreach ($files as $file) {
            self::assertMatchesRegularExpression('/^max_\d{13}_100_\d{6}\.data$/', basename($file));
            self::assertSame(
                "POST https://example.com/messages?user_id=1\nX-Test: request\nContent-Type: application/json\n\n"
                . '{"text":"test"}' . "\n" . str_repeat('=', 80) . "\n"
                . "HTTP 503\nX-Test: response\nContent-Type: application/json\n\n" . '{"error":"unavailable"}',
                file_get_contents($file),
            );
        }
    }

    public function testLogDataIsReadAfterTheRequest(): void
    {
        $completed = false;
        $body = self::createMock(BodyInterface::class);
        $body->method('getContentType')->willReturn('application/json');
        $body->expects(self::once())->method('getBody')->willReturnCallback(
            static function () use (&$completed): string {
                self::assertTrue($completed);

                return '{}';
            },
        );
        $client = self::createMock(HttpClientInterface::class);
        $client->expects(self::once())->method('request')->willReturnCallback(
            static function () use (&$completed): HttpResponse {
                $completed = true;

                return new HttpResponse(200);
            },
        );
        $logging = new LoggingHttpClient($client, $this->packageConfig(), $this->directory, 100);

        $logging->request(new HttpRequest('POST', 'https://example.com', body: $body));

        self::assertCount(1, $this->files());
    }

    public function testStreamBodiesAreOmittedWithoutReadingOrRewinding(): void
    {
        foreach ([true, false] as $seekable) {
            $stream = self::createMock(StreamInterface::class);
            $stream->expects(self::never())->method('tell');
            $stream->method('isSeekable')->willReturn($seekable);
            $stream->expects(self::never())->method('getContents');
            $stream->expects(self::never())->method('read');
            $stream->expects(self::never())->method('seek');
            $body = self::createStub(BodyInterface::class);
            $body->method('getBody')->willReturn($stream);
            $body->method('getContentType')->willReturn('application/octet-stream');
            $request = new HttpRequest('POST', 'https://example.com/upload', body: $body, timeout: 1234);
            $client = self::createMock(HttpClientInterface::class);
            $client
                ->expects(self::once())->method('request')->with(self::identicalTo($request))
                ->willReturn(new HttpResponse(200));

            (new LoggingHttpClient($client, $this->packageConfig(), $this->directory, 100))->request($request);
        }

        foreach ($this->files() as $file) {
            $data = file_get_contents($file);
            self::assertIsString($data);
            self::assertStringContainsString("\n\n[BODY OMITTED]\n" . str_repeat('=', 80), $data);
        }
    }

    public function testSubscriptionBodyIsOmittedWithoutReadingIt(): void
    {
        $body = self::createMock(BodyInterface::class);
        $body->expects(self::never())->method('getBody');
        $body->method('getContentType')->willReturn('application/json');
        $request = new HttpRequest('POST', 'https://example.com/api/subscriptions?version=1', body: $body);
        $response = new HttpResponse(200, body: '{"success":true}');
        $client = self::createMock(HttpClientInterface::class);
        $client->expects(self::once())->method('request')->with(self::identicalTo($request))->willReturn($response);
        $logging = new LoggingHttpClient($client, $this->packageConfig(), $this->directory, 100);

        self::assertSame($response, $logging->request($request));

        $files = $this->files();
        self::assertCount(1, $files);
        $data = file_get_contents($files[0]);
        self::assertIsString($data);
        self::assertStringContainsString("\n\n[SUBSCRIPTION BODY OMITTED]\n" . str_repeat('=', 80), $data);
        self::assertStringEndsWith('{"success":true}', $data);
    }

    public function testTransportExceptionIsLoggedAndRethrown(): void
    {
        $exception = new RuntimeException('Connection failed');
        $client = self::createStub(HttpClientInterface::class);
        $client->method('request')->willThrowException($exception);
        $logging = new LoggingHttpClient($client, $this->packageConfig(), $this->directory, 100);

        try {
            $logging->request(new HttpRequest('GET', 'https://example.com/me'));
            self::fail('The transport exception must be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        $files = $this->files();
        self::assertCount(1, $files);
        $data = file_get_contents($files[0]);
        self::assertIsString($data);
        self::assertStringContainsString(
            "GET https://example.com/me\n\n[NO BODY]\n" . str_repeat('=', 80)
            . "\nRuntimeException: Connection failed",
            $data,
        );
    }

    public function testUploaderBodyIsNotReadAndIsReplacedInLog(): void
    {
        $app = self::createStub(Application::class);
        $app->method('storagePath')->willReturn($this->directory);
        $body = self::createMock(BodyInterface::class);
        $body->expects(self::never())->method('getBody');
        $body->method('getContentType')->willReturn('application/octet-stream');
        $request = new HttpRequest('POST', 'https://example.com/upload', body: $body);
        $uploader = self::createMock(HttpClientInterface::class);
        $uploader
            ->expects(self::once())->method('request')->with(self::identicalTo($request))
            ->willReturn(new HttpResponse(200, 'application/json', '{"success":true}'));
        $config = new MaxApiConfig();
        $config->setHttpClientForUploader($uploader);

        (new LoggingApiClientConfigurator($app, $this->packageConfig()))->configureConfig($config, 100);
        $config->getHttpClientForUploader()->request($request);

        $files = $this->files();
        self::assertCount(1, $files);
        $data = file_get_contents($files[0]);
        self::assertIsString($data);
        self::assertStringContainsString("\n\n[BODY OMITTED]\n" . str_repeat('=', 80), $data);
        self::assertStringEndsWith('{"success":true}', $data);
    }

    public function testWriteAndReportFailuresDoNotReplaceTheTransportException(): void
    {
        mkdir($this->directory);
        $blocked = $this->directory . '/blocked.data';
        file_put_contents($blocked, 'not a directory');
        $exceptions = self::createMock(ExceptionHandler::class);
        $exceptions
            ->expects(self::once())->method('report')->with(self::isInstanceOf(RuntimeException::class))
            ->willThrowException(new RuntimeException('Reporting failed'));
        $this->container->instance(ExceptionHandler::class, $exceptions);
        $exception = new RuntimeException('Transport failed');
        $client = self::createStub(HttpClientInterface::class);
        $client->method('request')->willThrowException($exception);
        $logging = new LoggingHttpClient($client, $this->packageConfig(), $blocked, 100);

        try {
            $logging->request(new HttpRequest('GET', 'https://example.com'));
            self::fail('The transport exception must be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }

    public function testWriteFailureIsReportedWithoutChangingTheResponse(): void
    {
        mkdir($this->directory);
        $blocked = $this->directory . '/blocked.data';
        file_put_contents($blocked, 'not a directory');
        $exceptions = self::createMock(ExceptionHandler::class);
        $exceptions->expects(self::once())->method('report')->with(self::isInstanceOf(RuntimeException::class));
        $this->container->instance(ExceptionHandler::class, $exceptions);
        $app = self::createMock(Application::class);
        $app->method('storagePath')->willReturn($blocked);
        $response = new HttpResponse(200, body: 'response');
        $client = self::createMock(HttpClientInterface::class);
        $client->expects(self::once())->method('request')->willReturn($response);
        $config = new MaxApiConfig();
        $config->setHttpClient($client);

        (new LoggingApiClientConfigurator($app, $this->packageConfig()))->configureConfig($config, 100);

        self::assertSame($response, $config->getHttpClient()->request(new HttpRequest('GET', 'https://example.com')));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->container = new Container();
        $this->directory = sys_get_temp_dir() . '/max-http-logs-' . random_int(0, PHP_INT_MAX);
    }

    protected function tearDown(): void
    {
        foreach ($this->files() as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    /**
     * @return list<non-empty-string>
     */
    private function files(): array
    {
        $files = glob($this->directory . '/*.data');
        self::assertIsArray($files);

        return $files;
    }

    private function packageConfig(bool $enabled = true): PackageConfig
    {
        $config = new Repository([
            'max-bot' => [
                'modules' => ['http_logging' => ['api_log_enabled' => $enabled]],
            ],
        ]);

        return new PackageConfig($config, $this->container);
    }
}
