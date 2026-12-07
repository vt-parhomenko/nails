<?php

namespace App\Platform\Security\Casts;

use App\Platform\Security\ChannelSecret;
use App\Platform\Security\ChannelSecretsEncrypter;
use App\Platform\Security\ChannelSecretUnreadable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/**
 * Каст колонки з секретом каналу (channel_accounts.credentials, арх. 13.2.1): у БД — лише шифротекст
 * ChannelSecretsEncrypter, прив'язаний до id рядка; у моделі — ChannelSecret або null.
 *
 * id рядка має бути відомий до запису секрету (його генерує застосунок, а не DEFAULT БД): інакше шифротекст не було б
 * до чого прив'язати. Розшифрування — у момент читання атрибута, без кешу між запитами Octane: модель живе в межах
 * одного запиту чи задачі.
 *
 * @implements CastsAttributes<ChannelSecret|null, ChannelSecret|null>
 */
final class EncryptedChannelSecret implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws ChannelSecretUnreadable
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?ChannelSecret
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The encrypted channel secret {$key} must be stored as text.");
        }

        return self::encrypter()->decrypt(self::rowId($model, $attributes), $value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }

        return [$key => self::encrypter()->encrypt(self::rowId($model, $attributes), $value)];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function rowId(Model $model, array $attributes): string
    {
        $id = $attributes[$model->getKeyName()] ?? $model->getKey();

        return is_string($id) && $id !== '' ? $id : throw new LogicException('The row id must be known before its channel secret: the ciphertext is bound to it.');
    }

    private static function encrypter(): ChannelSecretsEncrypter
    {
        return app(ChannelSecretsEncrypter::class);
    }
}
