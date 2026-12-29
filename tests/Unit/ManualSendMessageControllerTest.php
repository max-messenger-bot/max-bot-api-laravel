<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use MaxMessenger\Laravel\Exceptions\ConfigurationException;
use MaxMessenger\Laravel\Facades\Max;
use MaxMessenger\Laravel\Support\Testing\RecordedRequest;
use MaxMessenger\Laravel\Tests\Manual\Controllers\SendMessageController;
use MaxMessenger\Laravel\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function data_get;

final class ManualSendMessageControllerTest extends TestCase
{
    /**
     * @return iterable<string, array{array{mini_app_payload?: string}, string|null}>
     */
    public static function payloads(): iterable
    {
        yield 'missing' => [[], null];
        yield 'empty' => [['mini_app_payload' => ''], null];
        yield 'zero' => [['mini_app_payload' => '0'], '0'];
        yield 'provided' => [['mini_app_payload' => 'order-42'], 'order-42'];
    }

    public function testRejectsInvalidRecipientConfiguration(): void
    {
        $this->config()->set('max-bot.mini_app.recipients', [
            42 => ['name' => 'Recipient', 'chat' => 'false'],
        ]);
        $controller = new SendMessageController($this->manager());

        $this->expectException(ConfigurationException::class);
        $controller->show();
    }

    /**
     * @param array{mini_app_payload?: string} $payloadInput
     */
    #[DataProvider('payloads')]
    public function testSendsOpenAppButtonWithOptionalPayload(array $payloadInput, ?string $expectedPayload): void
    {
        $this->setBots([
            self::MAIN => ['token' => 'token-main', 'params' => ['mini_app_username' => 'example_bot']],
        ]);
        $this->config()->set('max-bot.mini_app.recipients', [42 => ['name' => 'Recipient', 'chat' => false]]);
        $fake = Max::fake();
        $controller = new SendMessageController($this->manager());
        Route::get('/messages', $controller->show(...))->name('messages.index');
        Route::post('/messages', static fn(Request $request) => $controller->send($request));

        $this->postJson('/messages', $payloadInput + [
            'bot_id' => self::MAIN,
            'mini_app_bot_id' => self::MAIN,
            'recipient_id' => 42,
            'text' => 'Hello',
            'format' => 'plain',
        ])->assertRedirect('/messages');

        $fake->assertMessageSent(static function (RecordedRequest $request) use ($expectedPayload): bool {
            $button = data_get($request->body, 'attachments.0.payload.buttons.0.0');
            self::assertIsArray($button);
            self::assertSame('open_app', $button['type']);
            self::assertSame('example_bot', $button['web_app']);
            self::assertSame('42', $request->query['user_id']);
            if ($expectedPayload === null) {
                self::assertArrayNotHasKey('payload', $button);
            } else {
                self::assertSame($expectedPayload, $button['payload']);
            }

            return true;
        });
    }
}
