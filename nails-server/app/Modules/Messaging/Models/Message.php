<?php

namespace App\Modules\Messaging\Models;

use App\Modules\Messaging\Enums\MessageAuthor;
use App\Modules\Messaging\Enums\MessageDeliveryStatus;
use App\Modules\Messaging\Enums\MessageDirection;
use App\Modules\Messaging\Enums\MessageGuardStatus;
use App\Platform\Support\Casts\JsonObject;
use App\Platform\Tenancy\Eloquent\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Повідомлення в стрічці розмови (арх. 4.7): вхідне від клієнта чи вихідне (агент, майстер, система). Без DELETE для
 * nails_app; client:erase знеособлює. Змінюється лише Actions модуля Messaging.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property MessageDirection $direction
 * @property MessageAuthor $author_type
 * @property string|null $author_user_id
 * @property string|null $body
 * @property array<string, mixed> $payload
 * @property string|null $transcript
 * @property string|null $external_message_id
 * @property MessageDeliveryStatus|null $delivery_status
 * @property string|null $error
 * @property string|null $turn_id
 * @property string|null $outbound_message_id
 * @property MessageGuardStatus $guard_status
 * @property bool $filtered
 * @property Carbon|null $created_at
 */
final class Message extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'messages';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'author_type' => MessageAuthor::class,
            'payload' => JsonObject::class,
            'delivery_status' => MessageDeliveryStatus::class,
            'guard_status' => MessageGuardStatus::class,
            'filtered' => 'boolean',
        ];
    }
}
