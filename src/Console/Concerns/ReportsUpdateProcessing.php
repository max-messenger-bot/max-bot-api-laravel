<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Concerns;

use Illuminate\Console\Command;
use MaxMessenger\Bot\Model\Response\Update;
use Symfony\Component\Console\Formatter\OutputFormatter;

use function date;
use function hrtime;
use function sprintf;

/**
 * Выводит ход обработки событий в командах Long Polling.
 *
 * @psalm-require-extends Command
 */
trait ReportsUpdateProcessing
{
    /**
     * Выводит длительность обработки события и код ответа HTTP, если он получен.
     */
    private function reportUpdateFinished(float $startedAt, ?int $status): void
    {
        $this->line(sprintf(
            '<comment>Завершено за %.3f с | HTTP %s</comment>',
            (float) hrtime(true) / 1_000_000_000.0 - $startedAt,
            $status === null ? '—' : (string) $status,
        ));
    }

    /**
     * Выводит время начала и тип события, возвращает отметку для измерения длительности обработки.
     */
    private function reportUpdateStarted(Update $update): float
    {
        $this->line(sprintf(
            '<comment>%s</comment> <info>%s</info>',
            date('H:i:s'),
            OutputFormatter::escape($update->getUpdateTypeRaw()),
        ));

        return (float) hrtime(true) / 1_000_000_000.0;
    }
}
