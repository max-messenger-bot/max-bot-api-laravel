<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Update;

use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Events\UpdateReceived;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use Throwable;

use function hrtime;
use function round;
use function str_starts_with;
use function substr;

/**
 * Обрабатывает события МАКС для указанного бота.
 */
final class UpdateProcessor
{
    private ?Throwable $exception = null;

    public function __construct(
        private readonly BotManagerService $manager,
        private readonly PackageConfig $config,
        private readonly EventDispatcher $events,
    ) {}

    /**
     * @return Throwable|null Исключение обработки обновления или `null`, если исключения не было.
     */
    public function getException(): ?Throwable
    {
        return $this->exception;
    }

    /**
     * Отправляет событие Laravel и передаёт событие обработчикам бота.
     *
     * @return bool `true`, если обработка завершилась без исключения, `false`, если исключение было подавлено.
     */
    public function handle(int $botId, Update $update): bool
    {
        $startedAt = hrtime(true) ?: 0;
        $this->exception = null;

        try {
            $bot = $this->manager->bot($botId);

            if ($this->config->boolean('events') ?? false) {
                $this->events->dispatch(new UpdateReceived($botId, $update));
            }

            $handled = $bot->handleUpdate($update);

            try {
                $message = $handled ? 'MAX bot update handled.' : 'MAX bot update not handled.';
                $this->config->getLogger()->info($message, [
                    'bot' => $botId,
                    'duration' => self::elapsedSeconds($startedAt),
                ]);
            } catch (Throwable $loggingException) {
                $this->config->getSafeExceptionHandler()->report($loggingException);
            }
        } catch (Throwable $exception) {
            $this->handleProcessingException($botId, $exception, $startedAt);

            return false;
        }

        return true;
    }

    private static function elapsedSeconds(int|float $startedAt): float
    {
        /** @psalm-suppress InvalidOperand hrtime(true) возвращает int или float в зависимости от разрядности. */
        return round(((hrtime(true) ?: 0) - $startedAt) / 1_000_000_000, 3);
    }

    private function handleProcessingException(int $botId, Throwable $exception, int|float $startedAt): void
    {
        $this->exception = $exception;
        $suppress = false;
        foreach ($this->config->strings('suppress_exceptions') ?? [] as $rule) {
            $negated = str_starts_with($rule, '!');
            $type = $negated ? substr($rule, 1) : $rule;
            if ($exception instanceof $type) {
                $suppress = !$negated;

                break;
            }
        }

        try {
            $message = $suppress
                ? 'MAX bot update processing failed. Exception suppressed.'
                : 'MAX bot update processing failed. Exception propagated.';
            $this->config->getLogger()->error($message, [
                'bot' => $botId,
                'duration' => self::elapsedSeconds($startedAt),
                'exception' => $exception,
            ]);
        } catch (Throwable $loggingException) {
            $this->config->getSafeExceptionHandler()->report($loggingException);
        }

        if (!$suppress) {
            throw $exception;
        }
    }
}
