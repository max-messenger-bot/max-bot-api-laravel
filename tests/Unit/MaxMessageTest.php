<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Tests\Unit;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use LogicException;
use MaxMessenger\Bot\Model\Enum\TextFormat;
use MaxMessenger\Bot\Model\Request\NewMessageBody;
use MaxMessenger\Laravel\Notifications\MaxMessage;
use PHPUnit\Framework\TestCase;

final class MaxMessageTest extends TestCase
{
    public function testEmptyMessageIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The MAX notification message is empty.');

        (new MaxMessage())->toMessageBody(self::createStub(Factory::class));
    }

    public function testEmptyRenderedViewIsRejected(): void
    {
        $view = self::createMock(View::class);
        $view->expects(self::once())->method('render')->willReturn(" \n ");
        $views = self::createMock(Factory::class);
        $views->expects(self::once())->method('make')->with('notification', [])->willReturn($view);

        $this->expectException(LogicException::class);

        (new MaxMessage('fallback'))->view('notification')->toMessageBody($views);
    }

    public function testExplicitBodyTakesPrecedenceOverViewAndOptions(): void
    {
        $body = new NewMessageBody('SDK body', notify: true, format: TextFormat::Markdown);
        $views = self::createMock(Factory::class);
        $views->expects(self::never())->method('make');

        $message = (new MaxMessage('ignored'))->view('missing')->html()->silent()->body($body);

        self::assertSame($body, $message->toMessageBody($views));
        self::assertSame('SDK body', $body->getText());
        self::assertTrue($body->getNotify());
        self::assertSame(TextFormat::Markdown, $body->getFormat());
    }

    public function testFormattingAndSilentModeCanBeOverridden(): void
    {
        $views = self::createStub(Factory::class);
        $message = (new MaxMessage('text'))->markdown()->html()->silent();
        $body = $message->toMessageBody($views);

        self::assertSame(TextFormat::Html, $body->getFormat());
        self::assertFalse($body->getNotify());
        self::assertTrue($message->silent(false)->toMessageBody($views)->getNotify());
    }

    public function testRecipientSwitchClearsPreviousDestination(): void
    {
        $message = (new MaxMessage())->bot(101)->toChat(77)->toUser(42);

        self::assertSame(101, $message->getBotId());
        self::assertSame(42, $message->getUserId());
        self::assertNull($message->getChatId());

        $message->toChat(88);

        self::assertSame(88, $message->getChatId());
        self::assertNull($message->getUserId());
    }

    public function testTextReplacesPreviousLines(): void
    {
        $body = (new MaxMessage('old'))
            ->line('discarded')->text('replacement')->line()->line('last')
            ->toMessageBody(self::createStub(Factory::class));

        self::assertSame("replacement\n\nlast", $body->getText());
        self::assertTrue($body->getNotify());
        self::assertNull($body->getFormat());
    }

    public function testViewReceivesDataAndOverridesText(): void
    {
        $view = self::createMock(View::class);
        $view->expects(self::once())->method('render')->willReturn(" \nЗаказ 42\n ");
        $views = self::createMock(Factory::class);
        $views->expects(self::once())->method('make')->with('notification', ['id' => 42])->willReturn($view);

        $body = (new MaxMessage('ignored'))->view('notification', ['id' => 42])->toMessageBody($views);

        self::assertSame('Заказ 42', $body->getText());
    }
}
