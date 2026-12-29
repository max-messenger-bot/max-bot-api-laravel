<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use MaxMessenger\Bot\HttpClient\Exception\HttpResponse\Http\ForbiddenException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Facades\MaxMultipartFormUploader;
use MaxMessenger\Laravel\Facades\MaxUploader;
use MaxMessenger\Laravel\Support\Testing\FakeResponse;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Uploader\Content\StringContent;
use PHPUnit\Framework\Attributes\DataProvider;

final class UploaderFakeTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<MaxUploader|MaxMultipartFormUploader>}>
     */
    public static function facades(): iterable
    {
        yield 'resumable' => [MaxUploader::class];
        yield 'multipart' => [MaxMultipartFormUploader::class];
    }

    /**
     * @param class-string<MaxUploader|MaxMultipartFormUploader> $facade
     */
    #[DataProvider('facades')]
    public function testFakeCanReturnUploadErrors(string $facade): void
    {
        $fake = Max::fake([
            'POST /uploads' => FakeResponse::fromArray(['url' => 'https://upload.example.test/image']),
            'POST /image' => FakeResponse::fromArray(['code' => 'forbidden', 'message' => 'Upload denied'], 403),
        ]);

        try {
            $this->expectException(ForbiddenException::class);

            $facade::uploadImage(new StringContent('image content', 'image.jpg'));
        } finally {
            $fake->assertSent('POST /uploads');
            $fake->assertSent('POST /image');
            $fake->assertSentCount(2);
        }
    }

    /**
     * @param class-string<MaxUploader|MaxMultipartFormUploader> $facade
     */
    #[DataProvider('facades')]
    public function testFakeUploadsImageForSelectedBot(string $facade): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main'],
            self::SECOND => ['token' => 'token-second'],
        ]);
        $fake = Max::fake([
            'POST /uploads' => FakeResponse::fromArray(['url' => 'https://upload.example.test/image']),
            'POST /image' => FakeResponse::fromArray(['photos' => ['1' => ['token' => 'fake-image-token']]]),
        ]);

        $token = $facade::viaBot(self::SECOND)->uploadImage(new StringContent('image content', 'image.jpg'));

        self::assertSame('fake-image-token', $token);
        $fake->assertSentCount(2);
        $requests = $fake->recorded();
        self::assertSame(self::SECOND, $requests[0]->botId);
        self::assertSame('image', $requests[0]->query['type']);
        self::assertSame('/uploads', $requests[0]->path);
        self::assertSame(self::SECOND, $requests[1]->botId);
        self::assertSame('/image', $requests[1]->path);
        self::assertNull($requests[1]->body);
    }
}
