<?php

namespace App\Modules\Messaging\Models;

use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\ConversationAiState;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Розмова з клієнтом у каналі (арх. 4.7): одна на ідентичність. client_id повторює клієнта ідентичності (тригер БД).
 * Змінюється лише Actions модуля Messaging.
 *
 * @property string $id
 * @property string $tenant_id
 * @property ChannelKind $channel
 * @property string|null $channel_account_id
 * @property string $channel_identity_id
 * @property string|null $client_id
 * @property ConversationAiState $ai_state
 * @property Carbon|null $ai_resume_at
 * @property bool $pin_human
 * @property string|null $handoff_reason
 * @property bool $needs_attention
 * @property string|null $assigned_staff_id
 * @property Carbon|null $last_message_at
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $last_staff_reply_at
 * @property int $unread_for_staff
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Conversation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'conversations';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => ChannelKind::class,
            'ai_state' => ConversationAiState::class,
            'ai_resume_at' => 'datetime',
            'pin_human' => 'boolean',
            'needs_attention' => 'boolean',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'last_staff_reply_at' => 'datetime',
            'unread_for_staff' => 'integer',
            'version' => 'integer',
        ];
    }
}
