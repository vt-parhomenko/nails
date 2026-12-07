<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\NewClientConsent;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Фіксація згоди клієнта на обробку ПД (арх. 4.5, 15.2): документ і версія, хеш відрендереного тексту, мета, канал,
 * час, усічений IP, хеш User-Agent і доказ. Мінімізація ПД: IPv4 — до /24, IPv6 — до /48; User-Agent — лише SHA-256.
 *
 * Працює на з'єднанні й у транзакції тенанта викликача: згода комітиться разом із записом, до якого належить.
 */
final class RecordClientConsent
{
    public const string PURPOSE = 'booking_and_reminders';

    public function handle(Connection $db, string $tenantId, NewClientConsent $data): string
    {
        $id = (string) Str::uuid7();

        $db->table('client_consents')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'client_id' => $data->clientId,
            'consent_document_id' => $data->consent->documentId,
            'rendered_sha256' => $data->consent->renderedSha256,
            'purpose' => self::PURPOSE,
            'source' => $data->source->value,
            'granted_at' => $db->raw('now()'),
            'ip_truncated' => self::truncateIp($data->ip),
            'user_agent_hash' => $data->userAgent === null || $data->userAgent === '' ? null : hash('sha256', $data->userAgent),
            'evidence' => json_encode((object) $data->evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /**
     * IPv4 → a.b.c.0, IPv6 → перші 48 біт і нулі; не IP — null.
     */
    public static function truncateIp(?string $ip): ?string
    {
        $packed = $ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);

        if ($packed === false) {
            return null;
        }

        $keep = strlen($packed) === 4 ? 3 : 6;
        $truncated = inet_ntop(substr($packed, 0, $keep).str_repeat("\0", strlen($packed) - $keep));

        return $truncated === false ? null : $truncated;
    }
}
