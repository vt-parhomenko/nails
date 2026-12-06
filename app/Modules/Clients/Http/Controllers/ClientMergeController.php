<?php

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Actions\MergeClients;
use App\Modules\Clients\Actions\RevertClientMerge;
use App\Modules\Clients\Enums\MergeReason;
use App\Modules\Clients\Exceptions\ClientMergeNotFound;
use App\Modules\Clients\Exceptions\ClientMergeRejected;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Http\Requests\MergeClientsRequest;
use App\Modules\Clients\Http\Resources\ClientMergeResource;
use App\Modules\Clients\Policies\ClientPolicy;
use App\Modules\Clients\Support\ClientViews;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Склейка й роз'єднання клієнтів (арх. 4.5, 7.4). Склейка переносить записи до будь-якого майстра студії, тож — лише
 * власник (ClientPolicy).
 */
#[Group('Clients')]
final class ClientMergeController
{
    /**
     * Об'єднати клієнтів.
     *
     * `from_client_id` стає частиною `into_client_id`: його записи, згоди й розмовні назви переходять до `into`, а
     * порожні поля `into` (телефон, улюблений майстер) беруться з `from`; нотатки дописуються; чорний список
     * переходить. Ім'я лишається від `into`. Об'єднаного клієнта більше немає в списках. Скасувати —
     * `POST /client-merges/{id}/revert`. Лише власник.
     */
    public function store(
        MergeClientsRequest $request,
        MergeClients $merge,
        ClientPolicy $policy,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientViews $views,
        DatabaseManager $db,
    ): JsonResponse {
        $member = self::owner($members, $policy);

        try {
            $mergeId = $merge->handle(ClientController::connection($db), $member->tenantId, $request->fromClientId(), $request->intoClientId(),
                MergeReason::Manual, ActorKind::Staff, $member->staffId, $member->userId);
        } catch (ClientNotFound) {
            throw new NotFoundHttpException;
        } catch (ClientMergeRejected $e) {
            throw self::rejected($e, $e->clientId === $request->intoClientId() ? 'into_client_id' : 'from_client_id');
        }

        return self::resource($views, $tenants, $member, $mergeId)->response()->setStatusCode(201);
    }

    /**
     * Роз'єднати клієнтів.
     *
     * Повертає стан до склейки: записи, згоди й розмовні назви, що перейшли, — назад до `from`, поля `into` — як були
     * (якщо їх відтоді не змінювали). Створене після склейки лишається в `into`. Повторне роз'єднання чи склейка, яку вже
     * не повернути (клієнта відтоді змінили), — 422 з помилкою поля `merge`. Лише власник.
     *
     * @throws NotFoundHttpException
     * @throws ValidationException
     */
    public function revert(
        string $merge,
        RevertClientMerge $revert,
        ClientPolicy $policy,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientViews $views,
        DatabaseManager $db,
    ): ClientMergeResource {
        $member = self::owner($members, $policy);

        try {
            $revert->handle(ClientController::connection($db), $member->tenantId, $merge, ActorKind::Staff, $member->staffId, $member->userId);
        } catch (ClientMergeNotFound) {
            throw new NotFoundHttpException;
        } catch (ClientMergeRejected $e) {
            throw self::rejected($e, 'merge');
        }

        return self::resource($views, $tenants, $member, $merge);
    }

    private static function owner(MemberDirectory $members, ClientPolicy $policy): Member
    {
        $member = ClientController::member($members);

        return $policy->merge($member) ? $member : throw new AccessDeniedHttpException;
    }

    private static function resource(ClientViews $views, TenantDirectory $tenants, Member $member, string $mergeId): ClientMergeResource
    {
        return new ClientMergeResource($views->merge($mergeId) ?? throw new NotFoundHttpException, ClientController::timezone($tenants, $member));
    }

    private static function rejected(ClientMergeRejected $e, string $field): ValidationException
    {
        return ValidationException::withMessages([$field => __(match ($e->reason) {
            ClientMergeRejected::SAME_CLIENT => 'clients.merge_same_client',
            ClientMergeRejected::NOT_LIVE => 'clients.merge_not_live',
            ClientMergeRejected::ALREADY_REVERTED => 'clients.merge_already_reverted',
            ClientMergeRejected::PHONE_TAKEN => 'clients.merge_phone_taken',
            default => 'clients.merge_changed',
        })]);
    }
}
