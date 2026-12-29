<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Composer\Autoload\ClassLoader;
use MaxMessenger\Laravel\Exceptions\UploaderNotInstalledException;
use MaxMessenger\Laravel\Services\MaxMultipartFormUploaderService;
use MaxMessenger\Laravel\Services\MaxService;
use MaxMessenger\Laravel\Services\MaxUploaderService;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use MaxMessenger\Uploader\MaxMultipartFormUploader;
use MaxMessenger\Uploader\MaxUploader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use function class_exists;
use function spl_autoload_register;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UploaderDependencyTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<MaxUploaderService|MaxMultipartFormUploaderService>, class-string}>
     */
    public static function services(): iterable
    {
        yield 'resumable' => [MaxUploaderService::class, MaxUploader::class];
        yield 'multipart' => [MaxMultipartFormUploaderService::class, MaxMultipartFormUploader::class];
    }

    /**
     * @param class-string<MaxUploaderService|MaxMultipartFormUploaderService> $serviceClass
     * @param class-string $uploaderClass
     */
    #[DataProvider('services')]
    public function testMissingUploaderExplainsHowToInstallPackage(string $serviceClass, string $uploaderClass): void
    {
        $max = $this->application()->make(MaxService::class);
        self::assertFalse(class_exists($uploaderClass, false));
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->unregister();
            spl_autoload_register(static function (string $class) use ($loader, $uploaderClass): void {
                if ($class !== $uploaderClass) {
                    $loader->loadClass($class);
                }
            });
        }

        $this->expectException(UploaderNotInstalledException::class);
        $this->expectExceptionMessage(
            'The max-messenger-bot/max-bot-uploader-php package is not available. Install it: '
            . 'composer require max-messenger-bot/max-bot-uploader-php:"*"',
        );

        new $serviceClass($max);
    }
}
