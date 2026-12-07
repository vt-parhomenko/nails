<?php

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Clients\Models\ChannelIdentity;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Читання ідентичностей каналів для API й інших модулів (арх. 4.5): у транзакції тенанта (RLS, TenantScope).
 * Ім'я для показу — з профілю каналу («Ім'я Прізвище»), username — без «@».
 */
final class ChannelIdentityViews
{
    public function find(string $identityId): ?ChannelIdentityView
    {
        $identity = ChannelIdentity::query()->whereKey($identityId)->first();

        return $identity === null ? null : self::view($identity);
    }

    /**
     * @param  list<string>  $identityIds
     * @return array<string, ChannelIdentityView> за id ідентичності
     */
    public function findMany(array $identityIds): array
    {
        if ($identityIds === []) {
            return [];
        }

        $result = [];

        foreach (ChannelIdentity::query()->whereKey(array_values(array_unique($identityIds)))->get() as $identity) {
            $result[$identity->id] = self::view($identity);
        }

        return $result;
    }

    /**
     * Ідентичності клієнтів: спершу прив'язані надійно (verified, by_staff), далі кандидати; у межах — давніші першими.
     *
     * @param  list<string>  $clientIds
     * @return array<string, list<ChannelIdentityView>> за id клієнта
     */
    public function forClients(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        $result = [];

        foreach (ChannelIdentity::query()->whereIn('client_id', $clientIds)
            ->orderByRaw("case link_status when 'verified' then 0 when 'by_staff' then 1 else 2 end")
            ->orderBy('created_at')->orderBy('id')->get() as $identity) {
            $result[(string) $identity->client_id][] = self::view($identity);
        }

        return $result;
    }

    public static function view(ChannelIdentity $identity): ChannelIdentityView
    {
        $profile = $identity->profile;
        $name = trim(implode(' ', array_filter([
            is_string($profile['first_name'] ?? null) ? $profile['first_name'] : null,
            is_string($profile['last_name'] ?? null) ? $profile['last_name'] : null,
        ])));
        $username = is_string($profile['username'] ?? null) && $profile['username'] !== '' ? ltrim($profile['username'], '@') : null;

        return new ChannelIdentityView(
            id: $identity->id,
            channel: $identity->channel,
            channelAccountId: $identity->channel_account_id,
            externalUserId: $identity->external_user_id,
            clientId: $identity->client_id,
            linkStatus: $identity->link_status,
            displayName: $name === '' ? null : $name,
            username: $username,
            phoneE164: $identity->phone_e164,
            phoneSource: $identity->phone_source,
            phoneVerifiedAt: self::moment($identity->phone_verified_at),
            canMessage: $identity->can_message,
            startedAt: self::moment($identity->started_at),
            blockedBotAt: self::moment($identity->blocked_bot_at),
            lastInboundAt: self::moment($identity->last_inbound_at),
            createdAt: self::moment($identity->created_at) ?? CarbonImmutable::now(),
        );
    }

    private static function moment(?DateTimeInterface $moment): ?CarbonImmutable
    {
        return $moment === null ? null : CarbonImmutable::instance($moment);
    }
}
