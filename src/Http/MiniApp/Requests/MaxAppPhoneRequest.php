<?php

declare(strict_types=1);

namespace MaxMessenger\Laravel\Http\MiniApp\Requests;

use MaxMessenger\Bot\Exception\MaxSignValidator\DataExpiredException;
use MaxMessenger\Bot\Exception\MaxSignValidator\InvalidHashException;
use MaxMessenger\Laravel\Exceptions\MaxLogicException;
use MaxMessenger\Laravel\Http\MiniApp\Exceptions\MaxHttpException;
use MaxMessenger\Laravel\Services\BotManagerService;

/**
 * Запрос мини-приложения МАКС с проверкой подписанного номера телефона.
 */
class MaxAppPhoneRequest extends MaxAppRequest
{
    private ?string $phone = null;
    private ?int $phoneAuthDate = null;

    /**
     * @return string Проверенный номер телефона пользователя.
     */
    final public function getPhone(): string
    {
        return $this->phone ?? throw new MaxLogicException('MAX phone number has not been validated.');
    }

    /**
     * @return int Время создания подписи номера телефона в миллисекундах Unix.
     */
    final public function getPhoneAuthDate(): int
    {
        return $this->phoneAuthDate ?? throw new MaxLogicException('MAX phone number has not been validated.');
    }

    /**
     * Возвращает правила валидации полей, полученных от MAX Bridge.
     *
     * @return array<string, list<string>>
     */
    final public function rules(): array
    {
        $fields = $this->getPhoneFieldNames();

        /** @psalm-suppress DocblockTypeContradiction Проверяет имена полей от пользовательских подклассов. */
        if (!isset($fields['phone'], $fields['authDate'], $fields['hash'])) {
            throw new MaxLogicException('MAX phone fields must define phone, authDate, and hash.');
        }

        return [
            $fields['phone'] => ['required', 'string', 'regex:/\A\+?[0-9]{1,15}\z/'],
            $fields['authDate'] => ['required', 'string', 'max:13'],
            $fields['hash'] => ['required', 'string', 'max:64'],
        ];
    }

    /**
     * @return array{phone: non-empty-string, authDate: non-empty-string, hash: non-empty-string}
     *     Имена полей запроса для номера телефона, времени создания подписи и подписи.
     */
    protected function getPhoneFieldNames(): array
    {
        return ['phone' => 'phone', 'authDate' => 'authDate', 'hash' => 'hash'];
    }

    /**
     * @return positive-int|null Допустимый возраст подписи в секундах или `null` для значения валидатора.
     */
    protected function getPhoneMaxAge(): ?int
    {
        return null;
    }

    /**
     * Проверяет подпись полей для пользователя и бота из проверенных данных запуска.
     */
    protected function passedValidation(): void
    {
        if (isset($this->phone)) {
            return;
        }

        $fields = $this->getPhoneFieldNames();
        $validated = $this->validated();

        /** @var string $phone */
        $phone = $validated[$fields['phone']];
        /** @var string $authDate */
        $authDate = $validated[$fields['authDate']];
        /** @var string $hash */
        $hash = $validated[$fields['hash']];

        $bots = $this->container->make(BotManagerService::class);
        $authResult = $this->getVerifiedInitData();
        $userId = $authResult->getInitData()->getUser()->getId();
        $maxAge = $this->getPhoneMaxAge();
        /** @psalm-suppress DocblockTypeContradiction */
        if ($maxAge !== null && $maxAge < 1) {
            throw new MaxLogicException('The MAX phone signature max age must be a positive integer.');
        }

        try {
            $validator = $bots->makeSignValidator($authResult->getBotId());
            if ($maxAge === null) {
                $validator->validatePhoneNumber($phone, $authDate, $userId, $hash);
            } else {
                $validator->validatePhoneNumber($phone, $authDate, $userId, $hash, $maxAge);
            }
        } catch (InvalidHashException $exception) {
            throw MaxHttpException::unauthorized(
                'invalid_phone_hash',
                'Invalid MAX phone number signature.',
                $exception,
            );
        } catch (DataExpiredException $exception) {
            throw MaxHttpException::unauthorized(
                'phone_data_expired',
                'The MAX phone number signature timestamp is invalid or expired.',
                $exception,
            );
        }

        $this->phone = $phone;
        $this->phoneAuthDate = (int) $authDate;
    }
}
