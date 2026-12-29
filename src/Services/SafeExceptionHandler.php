<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Services;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Защищает исход операции от сбоев регистрации и консольного вывода исключений.
 */
final readonly class SafeExceptionHandler
{
    public function __construct(
        private ExceptionHandler $handler,
    ) {}

    /**
     * Выводит исключение в консоль средствами Symfony.
     *
     * @param OutputInterface $output Консольный вывод.
     * @param Throwable $e Исключение для вывода.
     */
    public function renderForConsole(OutputInterface $output, Throwable $e): void
    {
        try {
            (new ConsoleApplication())->renderThrowable($e, $output);
        } catch (Throwable) {
            // Сбой при выводе исключения не должен влиять на исход операции.
        }
    }

    /**
     * Передаёт исключение обработчику Laravel.
     *
     * @param Throwable $e Исключение для регистрации.
     */
    public function report(Throwable $e): void
    {
        try {
            $this->handler->report($e);
        } catch (Throwable) {
            // Сбой при регистрации исключения не должен влиять на исход операции.
        }
    }
}
