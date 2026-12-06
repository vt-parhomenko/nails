<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Actions\AddPortfolioItem;
use App\Modules\Tenants\Actions\DeletePortfolioItem;
use App\Modules\Tenants\Actions\ReorderPortfolio;
use App\Modules\Tenants\Actions\UpdatePortfolioItem;
use App\Modules\Tenants\Data\PortfolioItem;
use App\Modules\Tenants\Exceptions\PortfolioItemNotFound;
use App\Modules\Tenants\Http\Requests\ReorderPortfolioRequest;
use App\Modules\Tenants\Http\Requests\StorePortfolioItemRequest;
use App\Modules\Tenants\Http\Requests\UpdatePortfolioItemRequest;
use App\Modules\Tenants\Http\Resources\PortfolioItemResource;
use App\Modules\Tenants\Policies\TenantPolicy;
use App\Modules\Tenants\Support\LandingViews;
use App\Platform\Audit\ActorKind;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Портфоліо лендінгу в API майстра (арх. 7.4, 11.7): до 30 фото. Бачать усі учасники тенанта, змінює власник
 * (майстру студії — 403). На лендінгу фото з'являються одразу, щойно оброблені, без публікації.
 */
#[Group('Landing')]
final class PortfolioController
{
    /**
     * Фото портфоліо.
     *
     * Усі фото в порядку показу, зі станом обробки й адресами варіантів. Без сторінок: їх щонайбільше 30.
     */
    public function index(MemberDirectory $members, LandingViews $views): AnonymousResourceCollection
    {
        self::member($members);

        return PortfolioItemResource::collection(array_map(
            static fn (PortfolioItem $item): PortfolioItemResource => new PortfolioItemResource($item),
            $views->portfolio(),
        ));
    }

    /**
     * Додати фото.
     *
     * Лише власник. Multipart: `photo` (JPEG, PNG або WebP до 8 МБ, від 320 до 6000 пікселів по кожній стороні),
     * необов'язкові `caption`, `staff_id`, `service_id`. Фото стає останнім, зі станом `processing`; за кілька секунд —
     * `ready` (метадані й GPS вирізано) і з'являється на лендінгу. Понад 30 фото — 422.
     */
    public function store(StorePortfolioItemRequest $request, AddPortfolioItem $add, MemberDirectory $members, DatabaseManager $db): JsonResponse
    {
        $member = self::owner($members);
        $item = $add->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $request->item(), ActorKind::Staff, $member->staffId, $member->userId);

        return (new PortfolioItemResource($item))->response()->setStatusCode(201);
    }

    /**
     * Змінити фото.
     *
     * Лише власник. Підпис, майстер, послуга; `null` очищає. Заголовок `If-Match` — `version` фото.
     *
     * @throws VersionMismatch
     */
    public function update(string $item, UpdatePortfolioItemRequest $request, UpdatePortfolioItem $update, MemberDirectory $members, DatabaseManager $db): PortfolioItemResource
    {
        $member = self::owner($members);

        try {
            $updated = $update->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $item, RequireIfMatch::version($request), $request->changes(), ActorKind::Staff, $member->staffId, $member->userId);
        } catch (PortfolioItemNotFound) {
            throw new NotFoundHttpException;
        } catch (VersionConflict) {
            throw new VersionMismatch;
        }

        return new PortfolioItemResource($updated);
    }

    /**
     * Видалити фото.
     *
     * Лише власник. Фото зникає з лендінгу, файли видаляються. 204.
     */
    public function destroy(string $item, DeletePortfolioItem $delete, MemberDirectory $members, DatabaseManager $db): Response
    {
        $member = self::owner($members);

        try {
            $delete->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $item, ActorKind::Staff, $member->staffId, $member->userId);
        } catch (PortfolioItemNotFound) {
            throw new NotFoundHttpException;
        }

        return response()->noContent();
    }

    /**
     * Змінити порядок фото.
     *
     * Лише власник. `ids` — усі фото портфоліо в новому порядку, кожне один раз; інакше 422 (перечитайте перелік).
     * Відповідь — фото в новому порядку.
     */
    public function order(ReorderPortfolioRequest $request, ReorderPortfolio $reorder, MemberDirectory $members, LandingViews $views, DatabaseManager $db): AnonymousResourceCollection
    {
        $member = self::owner($members);
        $reorder->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $request->ids(), ActorKind::Staff, $member->staffId, $member->userId);

        return $this->index($members, $views);
    }

    private static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    private static function owner(MemberDirectory $members): Member
    {
        $member = self::member($members);

        if (! (new TenantPolicy)->manageLanding($member)) {
            throw new AccessDeniedHttpException;
        }

        return $member;
    }
}
