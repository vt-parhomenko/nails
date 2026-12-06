<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Identity\Enums\MembershipStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Членство користувача в тенанті (арх. 4.1). Глобальна таблиця без RLS: потрібна до визначення тенанта,
 * тож запити до неї завжди фільтрують за user_id (і за tenant_id, коли тенант уже відомий).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property MembershipRole $role
 * @property string $staff_id
 * @property MembershipStatus $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TenantMembership extends Model
{
    use HasUuids;

    protected $table = 'tenant_memberships';

    protected $fillable = ['tenant_id', 'user_id', 'role', 'staff_id', 'status'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => MembershipRole::class,
            'status' => MembershipStatus::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active;
    }
}
