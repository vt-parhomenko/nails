<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Actions\IssueStaffToken;
use App\Modules\Identity\Exceptions\LoginRejected;
use App\Modules\Identity\Http\Problems\LoginCodeInvalid;
use App\Modules\Identity\Http\Problems\NoActiveMembership;
use App\Modules\Identity\Http\Problems\TenantSuspended;
use App\Modules\Identity\Http\Requests\IssueTokenRequest;
use App\Modules\Identity\Http\Resources\IssuedTokenResource;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Вхід і вихід майстра (арх. 7.3, 7.4).
 *
 * Атрибут Group — лише для групування в openapi.json (у прод-образі Scramble немає, атрибут не читається).
 */
#[Group('Auth')]
final class AuthController
{
    /**
     * Вхід за кодом.
     *
     * Обмінює одноразовий код (SMS або `auth:login-code` оператора) на Bearer-токен майстра для одного тенанта.
     * Неправильний код, невідомий номер і вимкнений користувач дають ту саму відповідь `login_code_invalid`.
     * Кабінет призупинено — 403 `tenant_suspended`.
     * Обмеження: 5 спроб на код, 10 запитів за 15 хв з однієї IP-адреси.
     *
     * @unauthenticated
     *
     * @throws LoginCodeInvalid
     * @throws NoActiveMembership
     * @throws TenantSuspended
     */
    public function token(IssueTokenRequest $request, IssueStaffToken $issue, TenantDb $tenantDb, TenantDirectory $tenants): JsonResponse
    {
        try {
            $issued = $issue->handle($request->login());
        } catch (LoginRejected $e) {
            throw match ($e->reason) {
                LoginRejected::TENANT_NOT_ALLOWED => ValidationException::withMessages(['tenant_id' => __('auth.tenant_not_allowed')]),
                LoginRejected::NO_MEMBERSHIP => new NoActiveMembership,
                LoginRejected::TENANT_SUSPENDED => new TenantSuspended,
                default => new LoginCodeInvalid,
            };
        }

        $timezone = $tenantDb->run($issued->tenantId, fn (): ?string => $tenants->timezone($issued->tenantId));

        return (new IssuedTokenResource($issued, $timezone ?? 'UTC'))->response()->setStatusCode(201);
    }

    /**
     * Вихід.
     *
     * Відкликає поточний токен. Працює й тоді, коли членство в тенанті вже вимкнено.
     */
    public function logout(Request $request): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }
}
