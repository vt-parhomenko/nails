<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Contracts\MembershipResolver;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Членства: [user_id => [tenant_id => membership_id]]. Запам'ятовує, який тенант стояв у сесії БД
 * під час перевірки (вона має йти вже в транзакції тенанта, бо tenant_memberships під RLS).
 */
final class FakeMemberships implements MembershipResolver
{
    /** @var list<array{tenant: string, session_tenant: string}> */
    public array $calls = [];

    /**
     * @param  array<string, array<string, string>>  $memberships
     */
    public function __construct(private readonly array $memberships) {}

    public function activeMembershipId(string $tenantId, Authenticatable $user): ?string
    {
        $this->calls[] = ['tenant' => $tenantId, 'session_tenant' => Probe::session()['tenant']];

        return $this->memberships[(string) $user->getAuthIdentifier()][$tenantId] ?? null;
    }
}
