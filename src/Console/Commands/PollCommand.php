<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Console\Concerns\ChecksPollingAvailability;
use MaxMessenger\Laravel\Console\Concerns\ReportsUpdateProcessing;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Console\Concerns\ResolvesUpdateTypes;
use MaxMessenger\Laravel\Exceptions\TemporaryFailureExceptionInterface;
use MaxMessenger\Laravel\Services\BotManagerService;
use MaxMessenger\Laravel\Support\PackageConfig;
use MaxMessenger\Laravel\Update\UpdateDispatcherInterface;
use Throwable;

use function count;
use function is_numeric;
use function max;
use function min;
use function sprintf;

/**
 * Получает события бота через Long Polling и передаёт их тем же путём, что и Webhook.
 */
final class PollCommand extends Command
{
    use ChecksPollingAvailability;
    use ReportsUpdateProcessing;
    use ResolvesBots;
    use ResolvesUpdateTypes;

    protected $description = 'Получать события бота МАКС через Long Polling';
    protected $signature = 'max:poll
        {bot? : ID бота в МАКС}
        {--limit= : Максимум событий за запрос (1–1000)}
        {--timeout= : Время ожидания событий, секунд (0–90)}';

    public function handle(
        BotManagerService $manager,
        UpdateDispatcherInterface $dispatcher,
        PackageConfig $config,
    ): never {
        $definition = $this->selectBot($manager);
        $api = $manager->api($definition->id);

        $this->assertPollingAvailable($api, $definition->id);

        /** @var int<1, 1000> $limit */
        $limit = self::clamp($this->option('limit'), $config->integer('polling.limit') ?? 100, 1, 1000);
        /** @var int<0, 90> $timeout */
        $timeout = self::clamp($this->option('timeout'), $config->integer('polling.timeout') ?? 30, 0, 90);
        $types = $this->resolveUpdateTypes($definition, $config);

        $this->components->info(sprintf(
            'Бот "%s": получение событий через Long Polling. Ctrl+C для остановки.',
            $definition->id,
        ));

        $marker = null;
        while (true) {
            $list = $api->getUpdates($limit, $timeout, $marker, $types);
            foreach ($list->getUpdates() as $update) {
                $this->dispatchUpdate($dispatcher, $config, $definition->id, $update);
            }
            $marker = $list->getMarker() ?? $marker;

            if ($this->output->isVerbose() && count($list->getUpdates()) > 0) {
                $this->line(sprintf('Получено событий: %d', count($list->getUpdates())));
            }
        }
    }

    private static function clamp(mixed $option, int $default, int $min, int $max): int
    {
        return max($min, min($max, is_numeric($option) ? (int) $option : $default));
    }

    private function dispatchUpdate(
        UpdateDispatcherInterface $dispatcher,
        PackageConfig $config,
        int $botId,
        Update $update,
    ): void {
        $startedAt = $this->reportUpdateStarted($update);
        $status = 200;
        try {
            $dispatcher->dispatch($botId, $update);
        } catch (Throwable $exception) {
            $status = $exception instanceof TemporaryFailureExceptionInterface ? 503 : 500;
            $handler = $config->getSafeExceptionHandler();
            $handler->report($exception);
            $handler->renderForConsole($this->output, $exception);
        } finally {
            $this->reportUpdateFinished($startedAt, $status);
        }
    }
}
