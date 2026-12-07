<?php

namespace App\Modules\Clients\Models;

use App\Modules\Clients\Enums\IdentityChannel;
use App\Modules\Clients\Enums\IdentityLinkStatus;
use App\Modules\Clients\Enums\IdentityPhoneSource;
use App\Platform\Support\Casts\JsonObject;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Ідентичність клієнта в каналі (арх. 4.5, задача 2.1.1): користувач Telegram конкретного бота, номер SMS тощо.
 * Змінюється лише Actions модуля Clients (ResolveChannelIdentity, LinkChannelIdentity, UnlinkChannelIdentity, склейка
 * й стирання); читається для API й інших модулів — ChannelIdentityViews.
 *
 * @property string $id
 * @property string $tenant_id
 * @property IdentityChannel $channel
 * @property string|null $channel_account_id
 * @property string $external_user_id
 * @property string|null $client_id
 * @property array<string, mixed> $profile
 * @property string|null $phone_e164
 * @property IdentityLinkStatus $link_status
 * @property IdentityPhoneSource|null $phone_source
 * @property Carbon|null $phone_verified_at
 * @property bool $can_message
 * @property Carbon|null $started_at
 * @property Carbon|null $write_access_at
 * @property Carbon|null $blocked_bot_at
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ChannelIdentity extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'channel_identities';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => IdentityChannel::class,
            'link_status' => IdentityLinkStatus::class,
            'phone_source' => IdentityPhoneSource::class,
            'profile' => JsonObject::class,
            'phone_verified_at' => 'datetime',
            'can_message' => 'boolean',
            'started_at' => 'datetime',
            'write_access_at' => 'datetime',
            'blocked_bot_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }
}
