<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Messaging\Actions\ReencryptChannelSecrets;
use App\Modules\Ops\Console\OperatorCommand;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * channels:reencrypt-secrets (арх. 13.2.1, 14.7; задача 2.1.1): після ротації ключа секретів каналів перешифровує
 * credentials усіх акаунтів поточним ключем, щоб старий можна було прибрати з CHANNEL_SECRETS_PREVIOUS_KEYS.
 *
 * Порядок ротації: новий ключ → CHANNEL_SECRETS_KEY, старий → CHANNEL_SECRETS_PREVIOUS_KEYS → деплой → ця команда →
 * старий ключ прибирається з env. Акаунти із шифротекстом бере SECURITY DEFINER channel_secret_accounts() (зокрема
 * призупинених тенантів), перешифровує під nails_app у TenantDb::run() тенанта (RLS, арх. 5.5). Акаунт, який
 * не розшифровується жодним ключем, лишається як був — команда завершується з помилкою й називає його id.
 *
 *   docker compose run --rm ops channels:reencrypt-secrets
 */
final class ChannelsReencryptSecretsCommand extends OperatorCommand
{
    protected $signature = 'channels:reencrypt-secrets';

    protected $description = 'Перешифрувати секрети каналів (токени ботів) поточним ключем після його ротації';

    public function handle(DatabaseManager $databases, TenantDb $tenantDb, ReencryptChannelSecrets $reencrypt): int
    {
        /** @var array<string, list<string>> $accounts */
        $accounts = [];

        foreach ($databases->connection(TenantDb::CONNECTION)->select('select tenant_id, id from channel_secret_accounts()') as $row) {
            $accounts[(string) $row->tenant_id][] = (string) $row->id;
        }

        $done = 0;
        $failed = [];

        foreach ($accounts as $tenantId => $ids) {
            /** @var array{reencrypted: int, failed: list<string>} $result */
            $result = $tenantDb->run($tenantId, fn (Connection $db): array => $reencrypt->handle($db, $tenantId, $ids));
            $done += $result['reencrypted'];
            array_push($failed, ...$result['failed']);
        }

        foreach ($failed as $accountId) {
            $this->components->error(__('ops.channels_reencrypt.unreadable', ['account' => $accountId]));
        }

        $this->components->info(__('ops.channels_reencrypt.done', ['count' => $done]));

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
