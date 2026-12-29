<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Events;

use MaxMessenger\Bot\Model\Response\Update;

/**
 * Событие Laravel: бот получил событие МАКС.
 */
final readonly class UpdateReceived
{
    public function __construct(
        public int $botId,
        public Update $update,
    ) {}

    /**
     * @return array{botId: int, data: array}
     */
    public function __serialize(): array
    {
        return ['botId' => $this->botId, 'data' => $this->update->getRawData()];
    }

    /**
     * @param array{botId: int, data: array} $data
     */
    public function __unserialize(array $data): void
    {
        $this->botId = $data['botId'];
        $this->update = Update::newFromData($data['data']);
    }

    public function getUpdate(): Update
    {
        return $this->update;
    }
}
