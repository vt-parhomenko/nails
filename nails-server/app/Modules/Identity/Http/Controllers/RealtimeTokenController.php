<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Actions\IssueRealtimeToken;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Http\Resources\RealtimeTokenResource;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * POST /api/v1/realtime/token (арх. 7.3, 7.4, 7.7; задача 1.2.11).
 */
#[Group('Realtime')]
final class RealtimeTokenController
{
    /**
     * Токен підписки на події.
     *
     * JWT підписника хаба Mercure на 1 год лише з дозволеними топіками: свій топік користувача й топіки майстрів,
     * чиї дані видно (власнику — усіх майстрів тенанта, майстру студії — лише свій). Android відкриває `subscribe_url`
     * (SSE) із заголовком `Authorization: Bearer <token>`; heartbeat-коментар приходить кожні 25 с. SSE не є джерелом
     * істини: після перепідключення екран перечитується через REST.
     */
    public function __invoke(MemberDirectory $members, TenantDirectory $tenants, IssueRealtimeToken $issue): JsonResponse
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        $token = $issue->handle($member);

        return (new RealtimeTokenResource($token, $tenants->timezone($member->tenantId) ?? 'UTC'))
            ->response()
            ->setStatusCode(201)
            // Відповідь несе токен: жодних кешів.
            ->header('Cache-Control', 'no-store');
    }
}
