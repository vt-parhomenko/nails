<?php

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Actions\BlockClient;
use App\Modules\Clients\Actions\CreateClient;
use App\Modules\Clients\Actions\UnblockClient;
use App\Modules\Clients\Actions\UpdateClient;
use App\Modules\Clients\Data\ClientView;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Exceptions\ClientPhoneTaken;
use App\Modules\Clients\Http\Requests\BlockClientRequest;
use App\Modules\Clients\Http\Requests\CreateClientRequest;
use App\Modules\Clients\Http\Requests\ListClientsRequest;
use App\Modules\Clients\Http\Requests\UpdateClientRequest;
use App\Modules\Clients\Http\Resources\ClientResource;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Policies\ClientPolicy;
use App\Modules\Clients\Support\ChannelIdentityViews;
use App\Modules\Clients\Support\ClientViews;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Клієнти в API майстра (арх. 4.5, 5.6, 7.4). Тенант — тенант токена (tenant.token, транзакція на весь запит).
 * Майстер студії бачить і змінює лише клієнтів зі своїми записами й створених ним (VisibleToActor; інший — 404),
 * власник — усіх. Чорний список — лише власник (ClientPolicy). Склейка — ClientMergeController, історія записів
 * клієнта — Booking\Http\Controllers\ClientHistoryController.
 */
#[Group('Clients')]
final class ClientController
{
    /**
     * Список і пошук клієнтів.
     *
     * Без `q` — усі клієнти за ім'ям, курсорні сторінки (`cursor = meta.next_cursor`, доки він не `null`). З `q` —
     * найкращі збіги (до `per_page`) без наступних сторінок: ім'я чи його розмовна форма («Лена», «Лєна» знаходять
     * Олену й Альону), розмовна назва клієнта, цифри телефону (від трьох). `blocked=1` — лише чорний список.
     * Об'єднаних із кимось і видалених клієнтів у списку немає.
     */
    public function index(ListClientsRequest $request, MemberDirectory $members, TenantDirectory $tenants, ClientViews $views): AnonymousResourceCollection
    {
        $member = self::member($members);
        $timezone = self::timezone($tenants, $member);
        $search = $request->search();

        $page = $search === null
            ? $views->page($member, $request->blockedOnly(), $request->perPage())
            : new CursorPaginator($views->search($member, $search, $request->blockedOnly(), $request->perPage()), $request->perPage(), null, [
                'path' => $request->url(),
                'cursorName' => 'cursor',
                'parameters' => ['search_name', 'id'],
            ]);

        return ClientResource::collection($page->through(fn (Client|ClientView $client): ClientResource => new ClientResource($client, $timezone)));
    }

    /**
     * Клієнт.
     *
     * Картка з каналами клієнта (`channels`): Telegram-ідентичності, прив'язані за підтвердженим телефоном чи майстром,
     * і кандидати — «Можливо, це …» з дією «Об'єднати» (`POST /channel-identities/{id}/link`).
     *
     * @throws NotFoundHttpException
     */
    public function show(string $client, MemberDirectory $members, TenantDirectory $tenants, ClientViews $views, ChannelIdentityViews $identities): ClientResource
    {
        $member = self::member($members);
        $view = self::view($views, $member, $client);

        return new ClientResource($view, self::timezone($tenants, $member), $identities->forClients([$view->id])[$view->id] ?? []);
    }

    /**
     * Створити клієнта.
     *
     * Ім'я, як його записує майстер, і, за бажання, телефон і нотатки. Номер, який уже має інший клієнт, — 422 з
     * полем `phone`: такого клієнта треба знайти (`GET /clients?q=`) чи об'єднати. Майстер студії потім бачить
     * створеного ним клієнта.
     */
    public function store(
        CreateClientRequest $request,
        CreateClient $create,
        ClientPolicy $policy,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientViews $views,
        DatabaseManager $db,
    ): JsonResponse {
        $member = self::member($members);

        if (! $policy->create($member)) {
            throw new AccessDeniedHttpException;
        }

        try {
            $id = $create->handle(self::connection($db), $member->tenantId, $request->newClient(), ActorKind::Staff, $member->staffId, $member->userId);
        } catch (ClientPhoneTaken) {
            throw ValidationException::withMessages(['phone' => __('clients.phone_taken')]);
        }

        return (new ClientResource(self::view($views, $member, $id), self::timezone($tenants, $member)))->response()->setStatusCode(201);
    }

    /**
     * Змінити клієнта.
     *
     * Ім'я, телефон і нотатки; передані поля змінюються, решта лишається. Заголовок `If-Match` — `version` з останньої
     * відповіді: якщо клієнта тим часом змінили — 412 `version_mismatch`. Номер іншого клієнта — 422 з полем `phone`.
     *
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     */
    public function update(
        string $client,
        UpdateClientRequest $request,
        UpdateClient $update,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientViews $views,
        DatabaseManager $db,
    ): ClientResource {
        $member = self::member($members);
        self::view($views, $member, $client);

        self::found(function () use ($update, $db, $member, $client, $request): void {
            try {
                $update->handle(self::connection($db), $member->tenantId, $client, RequireIfMatch::version($request), $request->changes(),
                    ActorKind::Staff, $member->staffId, $member->userId);
            } catch (VersionConflict) {
                throw new VersionMismatch;
            } catch (ClientPhoneTaken) {
                throw ValidationException::withMessages(['phone' => __('clients.phone_taken')]);
            }
        });

        return new ClientResource(self::view($views, $member, $client), self::timezone($tenants, $member));
    }

    /**
     * Додати в чорний список.
     *
     * Клієнт більше не записується сам у жодному каналі: сторінка запису відповідає «зв'яжіться з майстром» (про
     * чорний список клієнту не повідомляється). Майстер записати його може. Повтор лише змінює причину. Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function block(
        string $client,
        BlockClientRequest $request,
        BlockClient $block,
        ClientPolicy $policy,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientViews $views,
        DatabaseManager $db,
    ): ClientResource {
        $member = self::owner($members, $policy);
        self::view($views, $member, $client);

        self::found(fn () => $block->handle(self::connection($db), $member->tenantId, $client, $request->reason(),
            ActorKind::Staff, $member->staffId, $member->userId));

        return new ClientResource(self::view($views, $member, $client), self::timezone($tenants, $member));
    }

    /**
     * Прибрати з чорного списку.
     *
     * Клієнт знову записується сам. Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function unblock(
        string $client,
        UnblockClient $unblock,
        ClientPolicy $policy,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ClientViews $views,
        DatabaseManager $db,
    ): ClientResource {
        $member = self::owner($members, $policy);
        self::view($views, $member, $client);

        self::found(fn () => $unblock->handle(self::connection($db), $member->tenantId, $client, ActorKind::Staff, $member->staffId, $member->userId));

        return new ClientResource(self::view($views, $member, $client), self::timezone($tenants, $member));
    }

    public static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    /** Чорний список і склейка зачіпають усю студію — лише власник (у соло єдиний учасник — власник). */
    public static function owner(MemberDirectory $members, ClientPolicy $policy): Member
    {
        $member = self::member($members);

        return $policy->block($member) ? $member : throw new AccessDeniedHttpException;
    }

    public static function timezone(TenantDirectory $tenants, Member $member): string
    {
        return $tenants->timezone($member->tenantId) ?? throw new NotFoundHttpException;
    }

    public static function connection(DatabaseManager $db): Connection
    {
        return $db->connection(TenantDb::CONNECTION);
    }

    /** Клієнт, якого учасник бачить, — інакше 404. */
    private static function view(ClientViews $views, Member $member, string $clientId): ClientView
    {
        return $views->find($member, $clientId) ?? throw new NotFoundHttpException;
    }

    private static function found(Closure $action): void
    {
        try {
            $action();
        } catch (ClientNotFound) {
            throw new NotFoundHttpException;
        }
    }
}
