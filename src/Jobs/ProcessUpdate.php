<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Update\UpdateProcessor;

/**
 * Задание обработки события МАКС.
 */
final class ProcessUpdate implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * Паузы перед повторами в секундах. Пустой список задаёт повторы без паузы.
     *
     * @var list<non-negative-int>
     */
    public array $backoff;
    /**
     * Помечать задание как неудачное при таймауте воркера.
     */
    public bool $failOnTimeout;
    /**
     * @var non-negative-int Максимальное время выполнения, секунд.
     */
    public int $timeout;
    /**
     * @var positive-int Максимальное число запусков задания с учётом первого.
     */
    public int $tries;

    /**
     * @param array $data Сырые данные события из API.
     */
    public function __construct(
        public readonly int $botId,
        public readonly array $data,
    ) {}

    /**
     * Обрабатывает событие и помечает задание как неудачное при подавленном исключении.
     */
    public function handle(UpdateProcessor $processor): void
    {
        if (!$processor->handle($this->botId, Update::newFromData($this->data))) {
            $this->fail($processor->getException());
        }
    }
}
