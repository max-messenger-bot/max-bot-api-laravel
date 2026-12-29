<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Console\Concerns;

use Illuminate\Console\Command;
use MaxMessenger\Laravel\Bot\BotDefinition;
use MaxMessenger\Laravel\Services\BotManagerService;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\RuntimeException;
use Throwable;

use function array_filter;
use function array_values;
use function count;
use function filter_var;
use function is_int;
use function Laravel\Prompts\select;
use function sprintf;

use const FILTER_VALIDATE_INT;

/**
 * Выбирает ботов для команд Artisan по аргументам, настройкам и интерактивному вводу.
 *
 * @psalm-require-extends Command
 */
trait ResolvesBots
{
    /**
     * Формирует подпись бота из идентификатора и имени для заголовков и сообщений консоли.
     */
    private static function botTitle(BotDefinition $definition): string
    {
        return '[' . $definition->id . ($definition->name !== null ? ' — ' . $definition->name : '') . '] ';
    }

    /**
     * Получает бота и оборачивает ошибку в консольное исключение, чтобы Laravel Collision не выводил подробный
     * отчёт при обычном запуске. Исходное исключение сохраняется для диагностики с --verbose.
     */
    private function getBotDefinition(BotManagerService $manager, ?int $id = null): BotDefinition
    {
        try {
            return $manager->definition($id);
        } catch (Throwable $exception) {
            throw new RuntimeException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Собирает список ботов для выполнения команды или интерактивного выбора.
     * При указанном `bot` возвращает только этого бота, без аргумента — всех ботов.
     *
     * @param bool $requiresToken Исключать ботов без токена.
     * @return non-empty-list<BotDefinition> Боты, соответствующие аргументам команды и требованию токена.
     */
    private function getDefinitions(BotManagerService $manager, bool $requiresToken = false): array
    {
        $botArgument = $this->argument('bot');
        if ($botArgument !== null) {
            $id = filter_var($botArgument, FILTER_VALIDATE_INT);
            if (!is_int($id)) {
                throw new InvalidArgumentException(sprintf('ID бота должен быть целым числом: %s', $botArgument));
            }

            $definition = $this->getBotDefinition($manager, $id);
            if ($requiresToken && !$definition->hasToken()) {
                throw new RuntimeException(self::botTitle($definition) . 'Токен у бота не настроен.');
            }

            return [$definition];
        }

        try {
            $definitions = $manager->definitions();
        } catch (Throwable $exception) {
            throw new RuntimeException($exception->getMessage(), previous: $exception);
        }
        if ($requiresToken) {
            $definitions
                = array_filter($definitions, static fn(BotDefinition $definition): bool => $definition->hasToken());
        }
        if ($definitions === []) {
            $message = $requiresToken
                ? 'Нет ботов с настроенным токеном.'
                : 'Боты не настроены.';

            throw new RuntimeException($message);
        }

        return array_values($definitions);
    }

    /**
     * Выбирает одного бота с настроенным токеном для выполнения команды.
     * Использует аргумент `bot`, единственного подходящего бота, интерактивный выбор или бота по умолчанию.
     */
    private function selectBot(BotManagerService $manager): BotDefinition
    {
        $definitions = $this->getDefinitions($manager, true);

        return $this->selectBotFromList($manager, $definitions, true);
    }

    /**
     * Выбирает одного бота для команды. Единственный вариант возвращает сразу, а при нескольких
     * предлагает выбор или использует бота по умолчанию в неинтерактивном режиме.
     *
     * @param non-empty-list<BotDefinition> $definitions
     */
    private function selectBotFromList(
        BotManagerService $manager,
        array $definitions,
        bool $requiresToken = false,
    ): BotDefinition {
        if (count($definitions) === 1) {
            return $definitions[0];
        }
        if (!$this->input->isInteractive()) {
            $definition = $this->getBotDefinition($manager);
            if ($requiresToken && !$definition->hasToken()) {
                throw new RuntimeException(self::botTitle($definition) . 'Токен у основного бота не настроен.');
            }

            return $definition;
        }

        $options = [];
        foreach ($definitions as $definition) {
            $options[$definition->id] = $definition->name !== null
                ? $definition->id . ' — ' . $definition->name
                : (string) $definition->id;
        }
        try {
            $defaultId = $manager->defaultId();
        } catch (Throwable) {
            $defaultId = null;
        }

        return $this->getBotDefinition($manager, (int) select('Выберите бота', $options, $defaultId));
    }

    /**
     * Определяет, для каких ботов выполнить команду, с учётом аргумента `bot` и опции `--all`.
     * Аргумент `bot` и опцию `--all` нельзя указывать одновременно.
     * Если ни `bot`, ни `--all` не указаны, запрашивает выбор из уже полученного списка.
     * Единственного подходящего бота возвращает сразу.
     * При нескольких ботах в неинтерактивном режиме использует бота по умолчанию.
     *
     * @param bool $requiresToken Исключать ботов без токена.
     * @return non-empty-list<BotDefinition> Все боты при `--all`, иначе один выбранный бот.
     */
    private function selectBots(BotManagerService $manager, bool $requiresToken = false): array
    {
        $all = $this->getDefinition()->hasOption('all') && $this->input->getOption('all') === true;
        $botArgument = $this->argument('bot');
        if ($all && $botArgument !== null) {
            throw new InvalidArgumentException('Аргумент bot и опцию --all нельзя указывать одновременно.');
        }

        $definitions = $this->getDefinitions($manager, $requiresToken);
        if ($all) {
            return $definitions;
        }

        return [$this->selectBotFromList($manager, $definitions, $requiresToken)];
    }
}
