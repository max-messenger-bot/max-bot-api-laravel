<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Laravel\Console\Concerns\ChecksPollingAvailability;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Services\BotManagerService;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function date;
use function json_encode;
use function preg_replace_callback;
use function sprintf;
use function substr;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Выводит сырые события бота, полученные через Long Polling, без обработки.
 */
final class DebugCommand extends Command
{
    use ChecksPollingAvailability;
    use ResolvesBots;

    protected $description = 'Показывать сырые события бота МАКС в реальном времени (без обработки)';
    protected $signature = 'max:debug
        {bot? : ID бота в МАКС}
        {--types=* : Типы событий (по умолчанию все)}';

    public function handle(BotManagerService $manager): never
    {
        $definition = $this->selectBot($manager);
        $api = $manager->api($definition->id);

        $this->assertPollingAvailable($api, $definition->id);

        $types = $this->option('types');
        $types = $types === [] ? null : $types;

        $this->components->info(sprintf('Бот "%s": ожидание событий. Ctrl+C — выход.', $definition->id));

        $marker = null;
        while (true) {
            $list = $api->getUpdates(100, 30, $marker, $types);
            foreach ($list->getUpdates() as $update) {
                $type = OutputFormatter::escape($this->escapeConsoleControls($update->getUpdateTypeRaw()));
                $this->line(sprintf('<comment>%s</comment> <info>%s</info>', date('H:i:s'), $type));
                $json = json_encode(
                    $update->getRawData(),
                    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                );
                $this->output->writeln($this->escapeConsoleControls($json, true), OutputInterface::OUTPUT_RAW);
            }
            $marker = $list->getMarker() ?? $marker;
        }
    }

    private function escapeConsoleControls(string $text, bool $preserveNewlines = false): string
    {
        $pattern = $preserveNewlines
            ? '/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u'
            : '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u';

        return preg_replace_callback(
            $pattern,
            static fn(array $match): string
                => $match[0] === "\x7f"
                ? '\\u007f'
                : substr(json_encode($match[0], JSON_THROW_ON_ERROR), 1, -1),
            $text,
        ) ?? throw new RuntimeException('Failed to escape console control characters.');
    }
}
