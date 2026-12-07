<?php

namespace App\Platform\Security;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;

/**
 * Без ключа секретів каналів застосунок не стартує (арх. 13.2.1, критерій задачі 2.1.1).
 *
 * Перевіряються процеси, що обслуговують роботу: HTTP-воркери (Octane на FrankenPHP — не консоль), запуск Octane,
 * Horizon і черги, планувальник, optimize і config:cache (entrypoint контейнера на сервері, тож контейнер падає одразу
 * з зрозумілим повідомленням) і саме перешифрування. Інші artisan-команди (package:discover під час збірки образу,
 * міграції, тести, перевірки CI без оточення) ключа не потребують і не перевіряються.
 */
final class ChannelSecretsKeyCheck
{
    /** Консольні команди, які запускають обслуговування або готують його до старту. */
    public const array SERVING_COMMANDS = [
        'octane:start', 'octane:frankenphp', 'octane:reload',
        'horizon', 'horizon:work', 'horizon:supervisor', 'queue:work', 'queue:listen',
        'schedule:work', 'schedule:run',
        'optimize', 'config:cache',
        'channels:reencrypt-secrets',
    ];

    /**
     * @throws MissingChannelSecretsKey
     */
    public static function enforce(Application $app, Repository $config): void
    {
        if (self::serving($app)) {
            ChannelSecretsEncrypter::assertConfigured($config);
        }
    }

    public static function serving(Application $app): bool
    {
        return ! $app->runningInConsole() || $app->runningConsoleCommand(...self::SERVING_COMMANDS);
    }
}
