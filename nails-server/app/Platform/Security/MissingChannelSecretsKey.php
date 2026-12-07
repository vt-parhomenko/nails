<?php

namespace App\Platform\Security;

use RuntimeException;

/**
 * Ключ шифрування секретів каналів не задано або він неправильний (арх. 13.2.1): застосунок не стартує, бо інакше
 * токен бота не можна ні зберегти, ні прочитати. Повідомлення каже, що саме не так і як згенерувати ключ, але не
 * повторює значення змінної.
 */
final class MissingChannelSecretsKey extends RuntimeException
{
    private const string HOW_TO = 'Generate a key with: php -r "echo \'base64:\'.base64_encode(random_bytes(32)), PHP_EOL;" '
        .'and put it into CHANNEL_SECRETS_KEY (env/app.env on the server, arch. 13.2.1).';

    public static function missing(): self
    {
        return new self('CHANNEL_SECRETS_KEY is not set: bot tokens and other channel secrets cannot be encrypted. '.self::HOW_TO);
    }

    public static function invalid(string $variable): self
    {
        return new self("{$variable} must contain base64-encoded 32 random bytes (AES-256-GCM). ".self::HOW_TO);
    }
}
