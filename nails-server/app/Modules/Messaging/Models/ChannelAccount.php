<?php

namespace App\Modules\Messaging\Models;

use App\Modules\Messaging\Enums\ChannelAccountStatus;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Platform\Security\Casts\EncryptedChannelSecret;
use App\Platform\Security\ChannelSecret;
use App\Platform\Support\Casts\JsonObject;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Підключений канал тенанта (арх. 4.7, 13.2.1; задача 2.1.1): бот Telegram (Viber, Instagram — пізніше).
 *
 * credentials — ChannelSecret через каст EncryptedChannelSecret: у БД лише шифротекст окремим ключем, прив'язаний до id
 * рядка (id генерує застосунок до запису секрету — HasUuids). Розшифровується лише при читанні атрибута в момент виклику
 * API каналу; у toArray()/JSON не потрапляє. Змінюється лише Actions модуля Messaging.
 *
 * @property string $id
 * @property string $tenant_id
 * @property ChannelKind $channel
 * @property string $external_account_id
 * @property string|null $username
 * @property string|null $display_name
 * @property ChannelSecret|null $credentials
 * @property string|null $credentials_fingerprint
 * @property Carbon|null $credentials_rotated_at
 * @property string|null $webhook_secret_hash
 * @property ChannelAccountStatus $status
 * @property Carbon $status_changed_at
 * @property array<string, mixed> $health
 * @property array<string, mixed> $meta
 * @property Carbon|null $last_health_check_at
 * @property string|null $last_error_code
 * @property string|null $last_error_message
 * @property Carbon|null $problem_notified_at
 * @property Carbon|null $connected_at
 * @property Carbon|null $disconnected_at
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ChannelAccount extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'channel_accounts';

    protected $guarded = ['tenant_id'];

    protected $hidden = ['credentials', 'credentials_fingerprint', 'webhook_secret_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => ChannelKind::class,
            'status' => ChannelAccountStatus::class,
            'credentials' => EncryptedChannelSecret::class,
            'credentials_rotated_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'health' => JsonObject::class,
            'meta' => JsonObject::class,
            'last_health_check_at' => 'datetime',
            'problem_notified_at' => 'datetime',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'version' => 'integer',
        ];
    }
}
