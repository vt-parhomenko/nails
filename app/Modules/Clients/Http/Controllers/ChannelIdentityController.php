<?php

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Actions\LinkChannelIdentity;
use App\Modules\Clients\Actions\UnlinkChannelIdentity;
use App\Modules\Clients\Exceptions\ChannelIdentityNotFound;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Http\Requests\LinkChannelIdentityRequest;
use App\Modules\Clients\Http\Resources\ChannelIdentityResource;
use App\Modules\Clients\Policies\ClientPolicy;
use App\Modules\Clients\Support\ChannelIdentityViews;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Прив'язка ідентичностей каналів до клієнтів (арх. 4.5, 7.4; задача 2.1.1). Зачіпає, які записи клієнта видно в
 * каналі, тож — лише власник, як і склейка (ClientPolicy).
 */
#[Group('Clients')]
final class ChannelIdentityController
{
    /**
     * Прив'язати ідентичність каналу до клієнта.
     *
     * «Можливо, це Олена» → «Об'єднати»: ідентичність стає `by_staff`, і в каналі (Telegram-бот, Mini App) клієнт бачить
     * усі свої записи, а розмова з'являється в клієнта. Уже прив'язана саме до цього клієнта (`verified` чи `by_staff`) —
     * без змін. Невідомий, об'єднаний чи видалений клієнт — 422 з полем `client_id`. Лише власник.
     *
     * @throws NotFoundHttpException
     * @throws ValidationException
     */
    public function link(
        string $identity,
        LinkChannelIdentityRequest $request,
        LinkChannelIdentity $link,
        ClientPolicy $policy,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ChannelIdentityViews $views,
        DatabaseManager $db,
    ): ChannelIdentityResource {
        $member = self::owner($members, $policy);

        try {
            $link->handle(ClientController::connection($db), $member->tenantId, $identity, $request->clientId(), ActorKind::Staff, $member->staffId, $member->userId);
        } catch (ChannelIdentityNotFound) {
            throw new NotFoundHttpException;
        } catch (ClientNotFound) {
            throw ValidationException::withMessages(['client_id' => __('clients.channel_identity_client_unknown')]);
        }

        return self::resource($views, $tenants, $member, $identity);
    }

    /**
     * Роз'єднати ідентичність каналу з клієнтом.
     *
     * Ідентичність стає `unlinked`: у каналі видно лише записи, створені нею самою, а розмова лишається без клієнта
     * (її бачить лише власник). Уже роз'єднана — без змін. Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function unlink(
        string $identity,
        UnlinkChannelIdentity $unlink,
        ClientPolicy $policy,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ChannelIdentityViews $views,
        DatabaseManager $db,
    ): ChannelIdentityResource {
        $member = self::owner($members, $policy);

        try {
            $unlink->handle(ClientController::connection($db), $member->tenantId, $identity, ActorKind::Staff, $member->staffId, $member->userId);
        } catch (ChannelIdentityNotFound) {
            throw new NotFoundHttpException;
        }

        return self::resource($views, $tenants, $member, $identity);
    }

    private static function owner(MemberDirectory $members, ClientPolicy $policy): Member
    {
        $member = ClientController::member($members);

        return $policy->linkChannel($member) ? $member : throw new AccessDeniedHttpException;
    }

    private static function resource(ChannelIdentityViews $views, TenantDirectory $tenants, Member $member, string $identityId): ChannelIdentityResource
    {
        return new ChannelIdentityResource($views->find($identityId) ?? throw new NotFoundHttpException, ClientController::timezone($tenants, $member));
    }
}
