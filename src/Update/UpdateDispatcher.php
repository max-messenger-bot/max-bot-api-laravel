<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Update;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use MaxMessenger\Bot\Model\Response\Update;
use MaxMessenger\Laravel\Jobs\ProcessUpdate;
use MaxMessenger\Laravel\Support\PackageConfig;

/**
 * Принимает события Webhook и Long Polling и передаёт их на обработку.
 */
final readonly class UpdateDispatcher implements UpdateDispatcherInterface
{
    public function __construct(
        private UpdateProcessor $processor,
        private PackageConfig $config,
        private BusDispatcher $bus,
    ) {}

    public function dispatch(int $botId, Update $update): void
    {
        if ($this->config->boolean('queue.enabled') ?? false) {
            $this->dispatchJob($botId, $update->getRawData());
        } else {
            $this->processor->handle($botId, $update);
        }
    }

    private function dispatchJob(int $botId, array $data): void
    {
        $job = new ProcessUpdate($botId, $data);
        $connection = $this->config->string('queue.connection');
        if ($connection !== null) {
            $job->onConnection($connection);
        }
        $queue = $this->config->string('queue.queue');
        if ($queue !== null) {
            $job->onQueue($queue);
        }
        $job->tries = $this->config->positiveInt('queue.tries') ?? 11;
        $job->timeout = $this->config->nonNegativeInt('queue.timeout') ?? 60;
        $job->failOnTimeout = $this->config->boolean('queue.fail_on_timeout') ?? true;
        $job->backoff = $this->config->nonNegativeIntList('queue.backoff')
            ?? [60, 150, 375, 938, 2344, 5859, 14648, 36621, 91553, 228882];

        $job->beforeCommit();
        $this->bus->dispatch($job);
    }
}
