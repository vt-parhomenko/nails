<?php

namespace App\Modules\Messaging\Actions;

use App\Platform\Security\ChannelSecret;
use App\Platform\Security\ChannelSecretsEncrypter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Новий секрет акаунта каналу (арх. 13.2.1; задача 2.1.1 — для підключення й заміни токена бота, 2.3.2): у колонку
 * credentials — лише шифротекст окремим ключем, прив'язаний до id рядка; поруч — SHA-256 секрету (повторне введення
 * того самого токена розпізнається без розшифрування) і момент заміни. Відкритий секрет у БД і журнали не потрапляє.
 */
final readonly class StoreChannelCredentials
{
    public function __construct(private ChannelSecretsEncrypter $encrypter) {}

    public function handle(Connection $db, string $tenantId, string $accountId, ChannelSecret $secret, CarbonImmutable $now): void
    {
        $updated = $db->table('channel_accounts')->where('tenant_id', $tenantId)->where('id', $accountId)->update([
            'credentials' => $this->encrypter->encrypt($accountId, $secret),
            'credentials_fingerprint' => $secret->fingerprint(),
            'credentials_rotated_at' => $now,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        if ($updated !== 1) {
            throw new LogicException('The channel account to store the secret for does not exist.');
        }
    }
}
