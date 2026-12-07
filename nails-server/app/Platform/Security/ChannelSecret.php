<?php

namespace App\Platform\Security;

use JsonSerializable;
use LogicException;
use SensitiveParameter;

/**
 * Відкритий секрет каналу (токен бота тощо, арх. 13.2.1) — лише в пам'яті й лише на час виклику API каналу.
 *
 * Об'єкт не перетворюється на рядок неявно: значення дає лише reveal(). У var_dump, журналах і JSON — позначка
 * замість значення; серіалізувати (payload задачі черги, кеш) заборонено — задачі несуть лише channel_account_id.
 */
final readonly class ChannelSecret implements JsonSerializable
{
    public function __construct(#[SensitiveParameter] private string $value)
    {
        if ($value === '') {
            throw new LogicException('A channel secret cannot be empty.');
        }
    }

    public function reveal(): string
    {
        return $this->value;
    }

    /** SHA-256 секрету: повторне введення того самого токена розпізнається без розшифрування (арх. 4.7). */
    public function fingerprint(): string
    {
        return hash('sha256', $this->value);
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }

    public function jsonSerialize(): string
    {
        return SecretRedactor::REDACTED;
    }

    /**
     * @return array{secret: string}
     */
    public function __debugInfo(): array
    {
        return ['secret' => SecretRedactor::REDACTED];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A channel secret must not be serialized: pass the channel account id instead.');
    }
}
