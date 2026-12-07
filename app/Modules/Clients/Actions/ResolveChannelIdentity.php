<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\InboundIdentity;
use App\Modules\Clients\Data\PhoneClaim;
use App\Modules\Clients\Data\ResolvedIdentity;
use App\Modules\Clients\Enums\IdentityLinkStatus;
use App\Modules\Clients\Enums\MergeReason;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * IdentityResolver вхідного конвеєра (арх. 4.5, 13.1; задача 2.1.1): ідентичність каналу для події і склейка за
 * телефоном. Викликається з Messaging (HandleInboundEvent) у транзакції тенанта; пізніше — з Mini App і клієнтського
 * агента, коли клієнт вводить номер (2.4, 2.5).
 *
 * 1. Upsert channel_identities за (тенант, канал, акаунт, зовнішній id) — рядок блокується до кінця транзакції;
 *    профіль — з останньої події; останній візит і вхідне; Start, дозвіл писати, блокування й розблокування бота.
 *    Клієнт, що сам написав боту (чи натиснув Start, кнопку, дав дозвіл), може отримувати повідомлення (can_message).
 * 2. Телефон за правилами склейки 4.5:
 *    - підтверджений (свій контакт Telegram, номер від майстра): ідентичність стає verified з живим клієнтом із цим
 *      номером; її клієнт без номера склеюється в нього (MergeClients, reason = verified_phone, актор system); клієнт
 *      ідентичності з іншим номером не склеюється — ідентичність переходить до клієнта з підтвердженим номером. Немає
 *      клієнта з номером — порожній номер клієнта ідентичності заповнюється (теж verified), інакше номер лишається на
 *      ідентичності, доки клієнт із ним не з'явиться (запис через Mini App чи агента);
 *    - непідтверджений (введено в чаті, Mini App): ідентичність, що вже має підтверджений номер чи прив'язку
 *      verified/by_staff, не змінюється; інакше — candidate до живого клієнта з цим номером (у каналі видно лише записи,
 *      створені самою ідентичністю), а без такого клієнта прив'язку-кандидата знято.
 *    Нових клієнтів резолвер не створює: клієнта створює запис (як на веб-сторінці), і тоді номер прив'язує ідентичність.
 */
final readonly class ResolveChannelIdentity
{
    /** Поля профілю каналу, які зберігаються в ідентичності (решта сирої події — лише в inbound_events). */
    private const array PROFILE_FIELDS = ['first_name', 'last_name', 'username', 'language_code'];

    public function __construct(
        private MergeClients $merge,
        private ClientSideEffects $effects,
    ) {}

    public function handle(Connection $db, string $tenantId, InboundIdentity $in): ResolvedIdentity
    {
        $at = $in->at;
        $row = $db->selectOne(<<<'SQL'
            insert into channel_identities (id, tenant_id, channel, channel_account_id, external_user_id, profile, created_at, updated_at)
            values (?, ?, ?, ?, ?, ?::jsonb, now(), now())
            on conflict on constraint channel_identities_external_unique do update set updated_at = channel_identities.updated_at
            returning id, (xmax = 0) as inserted
            SQL, [(string) Str::uuid7(), $tenantId, $in->channel->value, $in->channelAccountId, $in->externalUserId, self::profileJson($in->profile)]);

        $identityId = (string) $row->id;
        $created = (bool) $row->inserted;
        $identity = $db->table('channel_identities')->where('tenant_id', $tenantId)->where('id', $identityId)->lockForUpdate()->first()
            ?? throw new LogicException('The upserted channel identity is not visible.');

        $update = ['last_seen_at' => $at, 'updated_at' => $db->raw('now()')];

        if (self::profile($in->profile) !== []) {
            $update['profile'] = self::profileJson($in->profile);
        }

        if ($in->inbound || $in->started || $in->writeAccess || $in->unblocked) {
            // Клієнт сам діє в чаті з ботом: бот може йому писати, і бота він не блокує.
            $update['can_message'] = true;
            $update['blocked_bot_at'] = null;
        }

        if ($in->inbound) {
            $update['last_inbound_at'] = $at;
        }

        if ($in->started && $identity->started_at === null) {
            $update['started_at'] = $at;
        }

        if ($in->writeAccess) {
            $update['write_access_at'] = $at;
        }

        if ($in->blocked) {
            $update['blocked_bot_at'] = $at;
        }

        $clientId = $identity->client_id === null ? null : (string) $identity->client_id;
        $status = IdentityLinkStatus::from((string) $identity->link_status);
        $merged = null;

        if ($in->phone !== null) {
            [$clientId, $status, $merged, $phoneFields] = $this->claim($db, $tenantId, $identity, $in->phone, $at);
            $update += $phoneFields;
        }

        $db->table('channel_identities')->where('tenant_id', $tenantId)->where('id', $identityId)->update([
            ...$update,
            'client_id' => $clientId,
            'link_status' => $status->value,
        ]);

        if ($clientId !== $identity->client_id || $status->value !== $identity->link_status) {
            $this->effects->changed($tenantId, array_values(array_filter([$clientId, $identity->client_id === null ? null : (string) $identity->client_id])));
        }

        return new ResolvedIdentity($identityId, $clientId, $status, $created, $merged);
    }

    /**
     * @return array{0: string|null, 1: IdentityLinkStatus, 2: string|null, 3: array<string, mixed>}
     */
    private function claim(Connection $db, string $tenantId, stdClass $identity, PhoneClaim $phone, CarbonImmutable $at): array
    {
        $current = IdentityLinkStatus::from((string) $identity->link_status);
        $clientId = $identity->client_id === null ? null : (string) $identity->client_id;

        if (! $phone->verified) {
            // Підтверджений номер чи надійна прив'язка неперевіреним номером не змінюються.
            if ($identity->phone_verified_at !== null) {
                return [$clientId, $current, null, []];
            }

            $fields = ['phone_e164' => $phone->phoneE164, 'phone_source' => $phone->source->value, 'phone_verified_at' => null];

            if ($current->trusted()) {
                return [$clientId, $current, null, $fields];
            }

            $owner = self::liveByPhone($db, $tenantId, $phone->phoneE164, lock: false);

            return $owner === null
                ? [null, IdentityLinkStatus::Unlinked, null, $fields]
                : [(string) $owner->id, IdentityLinkStatus::Candidate, null, $fields];
        }

        $fields = ['phone_e164' => $phone->phoneE164, 'phone_source' => $phone->source->value, 'phone_verified_at' => $at];
        $owner = self::liveByPhone($db, $tenantId, $phone->phoneE164, lock: true);
        $client = $clientId === null ? null : $db->table('clients')->where('tenant_id', $tenantId)->where('id', $clientId)->first();
        $clientWithoutPhone = $client !== null && ClientRows::isLive($client) && $client->phone_e164 === null;

        if ($owner !== null) {
            $ownerId = (string) $owner->id;

            if ($clientWithoutPhone && $clientId !== $ownerId) {
                // Клієнт ідентичності без номера — та сама людина, що й клієнт із підтвердженим номером (арх. 4.5, п. 1).
                $this->merge->handle($db, $tenantId, (string) $clientId, $ownerId, MergeReason::VerifiedPhone, ActorKind::System, null);

                return [$ownerId, IdentityLinkStatus::Verified, $clientId, $fields];
            }

            return [$ownerId, IdentityLinkStatus::Verified, null, $fields];
        }

        if ($clientWithoutPhone) {
            $this->fillPhone($db, $tenantId, (string) $clientId, $phone, $at);

            return [$clientId, IdentityLinkStatus::Verified, null, $fields];
        }

        // Клієнт з іншим номером, якого прив'язав майстер чи підтвердив інший номер, лишається; здогад-кандидат, який
        // підтверджений номер не підтримує, знято. Без клієнта номер чекає на запис (Mini App, агент).
        return $current->trusted() ? [$clientId, $current, null, $fields] : [null, IdentityLinkStatus::Unlinked, null, $fields];
    }

    /** Порожній номер клієнта ідентичності — підтвердженим номером каналу (журнал client.update без ПД). */
    private function fillPhone(Connection $db, string $tenantId, string $clientId, PhoneClaim $phone, CarbonImmutable $at): void
    {
        $client = ClientRows::lockLive($db, $tenantId, $clientId);

        $db->table('clients')->where('tenant_id', $tenantId)->where('id', $clientId)->update([
            'phone_e164' => $phone->phoneE164,
            'phone_source' => $phone->source->value,
            'phone_verified_at' => $at,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            ActorKind::System,
            null,
            entityType: 'client',
            entityId: $clientId,
            operation: 'client.update',
            after: ['changed' => ['phone'], 'phone_source' => $phone->source->value, 'phone_verified' => true],
            versionAfter: (int) $client->version + 1,
        );
    }

    private static function liveByPhone(Connection $db, string $tenantId, string $phoneE164, bool $lock): ?stdClass
    {
        $query = $db->table('clients')
            ->where('tenant_id', $tenantId)
            ->where('phone_e164', $phoneE164)
            ->whereNull('merged_into_id')
            ->whereNull('erased_at');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * @param  array<string, string>  $profile
     * @return array<string, string>
     */
    private static function profile(array $profile): array
    {
        $result = [];

        foreach (self::PROFILE_FIELDS as $field) {
            $value = trim((string) ($profile[$field] ?? ''));

            if ($value !== '') {
                $result[$field] = mb_substr($value, 0, 128);
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $profile
     */
    private static function profileJson(array $profile): string
    {
        return (string) json_encode((object) self::profile($profile), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
