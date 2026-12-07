<?php

namespace App\Modules\Messaging\Actions;

use App\Platform\Security\ChannelSecretsEncrypter;
use App\Platform\Security\ChannelSecretUnreadable;
use Illuminate\Database\Connection;

/**
 * Перешифрування секретів акаунтів тенанта поточним ключем після ротації (channels:reencrypt-secrets, арх. 13.2.1):
 * кожен рядок — під FOR UPDATE, секрет розшифровується будь-яким із ключів (поточний і CHANNEL_SECRETS_PREVIOUS_KEYS) і
 * шифрується поточним. Сам секрет не змінюється, тож credentials_rotated_at і відбиток лишаються. Рядок, який не
 * розшифровується жодним ключем, лишається як був — його id повертається в failed.
 */
final readonly class ReencryptChannelSecrets
{
    public function __construct(private ChannelSecretsEncrypter $encrypter) {}

    /**
     * @param  list<string>  $accountIds
     * @return array{reencrypted: int, failed: list<string>}
     */
    public function handle(Connection $db, string $tenantId, array $accountIds): array
    {
        $reencrypted = 0;
        $failed = [];

        $rows = $db->table('channel_accounts')->where('tenant_id', $tenantId)->whereIn('id', $accountIds)->whereNotNull('credentials')
            ->orderBy('id')->lockForUpdate()->get(['id', 'credentials']);

        foreach ($rows as $row) {
            try {
                $ciphertext = $this->encrypter->reencrypt((string) $row->id, (string) $row->credentials);
            } catch (ChannelSecretUnreadable) {
                $failed[] = (string) $row->id;

                continue;
            }

            $db->table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $row->id)
                ->update(['credentials' => $ciphertext, 'updated_at' => $db->raw('now()')]);
            $reencrypted++;
        }

        return ['reencrypted' => $reencrypted, 'failed' => $failed];
    }
}
