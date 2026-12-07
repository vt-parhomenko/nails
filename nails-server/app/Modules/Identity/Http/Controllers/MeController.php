<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Me;
use App\Modules\Identity\Http\Resources\MeResource;
use App\Modules\Identity\Models\User;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/v1/me (арх. 7.4, 10.8).
 */
#[Group('Auth')]
final class MeController
{
    /**
     * Поточний користувач.
     *
     * Користувач, тенант токена (режим соло/студія, часовий пояс), роль і майстри, яких він бачить (арх. 10.8).
     */
    public function __invoke(Request $request, MemberDirectory $members, TenantDirectory $tenants): MeResource
    {
        $user = $request->user();
        $member = $members->current();

        if (! $user instanceof User || $member === null) {
            throw new AccessDeniedHttpException;
        }

        $tenant = $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;

        // Власник — усі активні майстри, майстер студії — лише він сам (Member::staffScope(), арх. 5.6).
        $scope = $member->staffScope();
        $own = $scope === null ? null : $tenants->staffMember($scope);
        $staff = $scope === null ? $tenants->activeStaff() : ($own === null ? [] : [$own]);

        return new MeResource(new Me(
            userId: $user->id,
            userName: $user->name,
            phoneE164: $user->phone_e164,
            tenant: $tenant,
            role: $member->role,
            staffId: $member->staffId,
            staff: $staff,
        ));
    }
}
