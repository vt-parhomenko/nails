<?php

namespace App\Platform\Security;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use JsonException;
use SensitiveParameter;

/**
 * Шифрування секретів каналів (токени ботів) окремим ключем (арх. 13.2.1, задача 2.1.1).
 *
 * - Звичайний Illuminate\Encryption\Encrypter з шифром AES-256-GCM і ключем CHANNEL_SECRETS_KEY, не APP_KEY: ключі
 *   ротуються незалежно, а витік APP_KEY токенів не розкриває. Попередні ключі (CHANNEL_SECRETS_PREVIOUS_KEYS) лише
 *   розшифровують — той самий механізм previousKeys(), що й в APP_KEY.
 * - Шифротекст прив'язаний до рядка: шифрується {"v":1,"aid":"<channel_account_id>","secret":"<токен>"}, і під час
 *   розшифрування aid має збігтися з id рядка. Скопійований в інший рядок чи тенант шифротекст не читається.
 * - Без стану: ключі беруться з конфігурації на кожен виклик (для Octane безпечно; тести ротації змінюють конфігурацію).
 *   Відкритий секрет живе лише в ChannelSecret на час виклику API каналу.
 */
final readonly class ChannelSecretsEncrypter
{
    public const string CIPHER = 'aes-256-gcm';

    public const string KEY_VARIABLE = 'CHANNEL_SECRETS_KEY';

    public const string PREVIOUS_KEYS_VARIABLE = 'CHANNEL_SECRETS_PREVIOUS_KEYS';

    private const int FORMAT = 1;

    public function __construct(private Repository $config) {}

    public function encrypt(string $accountId, ChannelSecret $secret): string
    {
        return $this->encrypter()->encryptString((string) json_encode(
            ['v' => self::FORMAT, 'aid' => $accountId, 'secret' => $secret->reveal()],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * @throws ChannelSecretUnreadable
     */
    public function decrypt(string $accountId, #[SensitiveParameter] string $ciphertext): ChannelSecret
    {
        try {
            $data = json_decode($this->encrypter()->decryptString($ciphertext), true, 3, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw new ChannelSecretUnreadable(ChannelSecretUnreadable::INVALID, $accountId);
        }

        if (! is_array($data) || ($data['v'] ?? null) !== self::FORMAT || ! is_string($data['secret'] ?? null) || $data['secret'] === '') {
            throw new ChannelSecretUnreadable(ChannelSecretUnreadable::INVALID, $accountId);
        }

        if (! is_string($data['aid'] ?? null) || ! hash_equals($data['aid'], $accountId)) {
            throw new ChannelSecretUnreadable(ChannelSecretUnreadable::FOREIGN_ROW, $accountId);
        }

        return new ChannelSecret($data['secret']);
    }

    /**
     * Той самий секрет, зашифрований поточним ключем (channels:reencrypt-secrets після ротації ключа).
     *
     * @throws ChannelSecretUnreadable
     */
    public function reencrypt(string $accountId, #[SensitiveParameter] string $ciphertext): string
    {
        return $this->encrypt($accountId, $this->decrypt($accountId, $ciphertext));
    }

    /**
     * Ключ задано й він придатний для AES-256-GCM; попередні ключі — теж. Інакше застосунок не стартує
     * (ChannelSecretsKeyCheck) — з повідомленням, що саме не так.
     *
     * @throws MissingChannelSecretsKey
     */
    public static function assertConfigured(Repository $config): void
    {
        self::currentKey($config);
        self::previousKeys($config);
    }

    private function encrypter(): Encrypter
    {
        return (new Encrypter(self::currentKey($this->config), self::CIPHER))->previousKeys(self::previousKeys($this->config));
    }

    private static function currentKey(Repository $config): string
    {
        $value = $config->get('channels.secrets.key');

        if (! is_string($value) || trim($value) === '') {
            throw MissingChannelSecretsKey::missing();
        }

        return self::decodeKey($value, self::KEY_VARIABLE);
    }

    /**
     * @return list<string>
     */
    private static function previousKeys(Repository $config): array
    {
        $values = $config->get('channels.secrets.previous_keys', []);

        return array_values(array_map(
            static fn (mixed $value): string => is_string($value) ? self::decodeKey($value, self::PREVIOUS_KEYS_VARIABLE) : throw MissingChannelSecretsKey::invalid(self::PREVIOUS_KEYS_VARIABLE),
            is_array($values) ? $values : [],
        ));
    }

    /** «base64:…» чи просто base64 — 32 байти. */
    private static function decodeKey(#[SensitiveParameter] string $value, string $variable): string
    {
        $encoded = str_starts_with($value, 'base64:') ? substr($value, 7) : $value;
        $key = base64_decode(trim($encoded), true);

        if ($key === false || ! Encrypter::supported($key, self::CIPHER)) {
            throw MissingChannelSecretsKey::invalid($variable);
        }

        return $key;
    }
}
