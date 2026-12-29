<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Commands;

use Illuminate\Console\Command;
use MaxMessenger\Bot\Exception\AccessTokenException;
use MaxMessenger\Bot\HttpClient\Exception\HttpResponse\Http\UnauthorizedException;
use MaxMessenger\Laravel\Console\Concerns\ResolvesBots;
use MaxMessenger\Laravel\Services\BotManagerService;
use Throwable;

use function sprintf;

/**
 * Показывает ботов с некорректными токенами доступа.
 */
final class TokensCheckCommand extends Command
{
    use ResolvesBots;

    protected $description = 'Показать ботов с некорректными токенами МАКС';
    protected $signature = 'max:tokens:check
        {bot? : ID бота в МАКС}';

    public function handle(BotManagerService $manager): int
    {
        $rows = [];
        foreach ($this->getDefinitions($manager, true) as $definition) {
            try {
                $info = $manager->api($definition->id)->getMyInfo();
            } catch (UnauthorizedException|AccessTokenException $exception) {
                $code = $exception instanceof UnauthorizedException ? $exception->getError()?->getCode() : null;
                $reason = $code === null
                    ? $exception->getMessage()
                    : sprintf('[%s] %s', $code, $exception->getMessage());
                $rows[] = [(string) $definition->id, $definition->name ?? '', $reason];

                continue;
            } catch (Throwable) {
                $rows[] = [(string) $definition->id, $definition->name ?? '', 'Не удалось проверить токен'];

                continue;
            }

            if ($info->getUserId() !== $definition->id) {
                $reason = sprintf('Токен принадлежит боту %d', $info->getUserId());
                $rows[] = [(string) $definition->id, $definition->name ?? '', $reason];
            }
        }

        if ($rows === []) {
            $this->output->success('Проблем с токенами не обнаружено.');

            return self::SUCCESS;
        }

        $this->table(['ID бота', 'Имя бота', 'Проблема'], $rows, tableStyle: 'box');

        return self::FAILURE;
    }
}
