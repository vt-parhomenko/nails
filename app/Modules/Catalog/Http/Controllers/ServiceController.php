<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Actions\DeleteService;
use App\Modules\Catalog\Actions\SetComboItems;
use App\Modules\Catalog\Actions\SetServiceAddons;
use App\Modules\Catalog\Actions\SetServiceAliases;
use App\Modules\Catalog\Actions\UpdateService;
use App\Modules\Catalog\Data\ServiceView;
use App\Modules\Catalog\Exceptions\ServiceNotFound;
use App\Modules\Catalog\Exceptions\ServiceUsedInCombos;
use App\Modules\Catalog\Http\Problems\ServiceInUse;
use App\Modules\Catalog\Http\Requests\ComboItemsRequest;
use App\Modules\Catalog\Http\Requests\CreateServiceRequest;
use App\Modules\Catalog\Http\Requests\ServiceAddonsRequest;
use App\Modules\Catalog\Http\Requests\ServiceAliasesRequest;
use App\Modules\Catalog\Http\Requests\UpdateServiceRequest;
use App\Modules\Catalog\Http\Resources\ServiceResource;
use App\Modules\Catalog\Policies\ServicePolicy;
use App\Modules\Catalog\Support\ServiceViews;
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
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Послуги тенанта в API майстра (арх. 4.3, 7.4). Послуги спільні на студію: дивитися можуть усі учасники, змінювати —
 * лише власник (майстру студії — 403). Тенант — завжди тенант токена (tenant.token, транзакція на весь запит).
 * Залежності — через параметри методів: екземпляр контролера маршрут тримає між запитами Octane, а MemberDirectory,
 * TenantDirectory і Actions зі scoped-залежностями — свої на кожен запит.
 */
#[Group('Services')]
final class ServiceController
{
    /**
     * Список послуг.
     *
     * Усі послуги тенанта (активні й неактивні, без видалених) за порядком `position`, потім назвою; увесь список
     * одразу, без сторінок. Послуги з довідника й свої мають однакову форму.
     */
    public function index(MemberDirectory $members, TenantDirectory $tenants, ServiceViews $views): AnonymousResourceCollection
    {
        $currency = self::currency($tenants, self::member($members));

        return ServiceResource::collection(array_map(
            static fn (ServiceView $service): ServiceResource => new ServiceResource($service, $currency),
            $views->all(),
        ));
    }

    /**
     * Послуга.
     *
     * @throws NotFoundHttpException
     */
    public function show(string $service, MemberDirectory $members, TenantDirectory $tenants, ServiceViews $views): ServiceResource
    {
        $member = self::member($members);

        return new ServiceResource($views->find($service) ?? throw new NotFoundHttpException, self::currency($tenants, $member));
    }

    /**
     * Створити послугу.
     *
     * З довідника (`catalog_service_id` — категорію визначає довідник) або свою (категорія `catalog_category_id`
     * необов'язкова). Назву, ціну й тривалість задає майстер. Комбо одразу отримує склад (`combo_item_ids`). Нова
     * послуга доступна всім майстрам студії; власні ціну й тривалість майстра задає `PUT /staff/{id}/services`.
     * Лише власник.
     */
    public function store(
        CreateServiceRequest $request,
        CreateService $create,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ServiceViews $views,
        DatabaseManager $db,
    ): JsonResponse {
        $member = self::owner($members);
        $id = $create->handle(self::connection($db), $member->tenantId, $request->newService(), ActorKind::Staff, $member->staffId, $member->userId);

        return (new ServiceResource(self::view($views, $id), self::currency($tenants, $member)))->response()->setStatusCode(201);
    }

    /**
     * Змінити послугу.
     *
     * Передані поля змінюються, решта лишається; `null` очищає необов'язкове поле. Тип не змінюється. Заголовок
     * `If-Match` — `version` з останньої відповіді: якщо послугу тим часом змінили — 412 `version_mismatch`.
     * Лише власник.
     *
     * @throws VersionMismatch
     * @throws NotFoundHttpException
     */
    public function update(
        string $service,
        UpdateServiceRequest $request,
        UpdateService $update,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ServiceViews $views,
        DatabaseManager $db,
    ): ServiceResource {
        $member = self::owner($members);

        self::found(function () use ($update, $db, $member, $service, $request): void {
            try {
                $update->handle(self::connection($db), $member->tenantId, $service, RequireIfMatch::version($request),
                    $request->changes(), ActorKind::Staff, $member->staffId, $member->userId);
            } catch (VersionConflict) {
                throw new VersionMismatch;
            }
        });

        return new ServiceResource(self::view($views, $service), self::currency($tenants, $member));
    }

    /**
     * Видалити послугу.
     *
     * Наявні записи на неї лишаються. Послугу, що входить до комбо, не видалити — 409 `service_in_use` зі списком
     * цих комбо (`combos`): спершу приберіть її зі складу. Лише власник.
     *
     * @throws ServiceInUse
     * @throws NotFoundHttpException
     */
    public function destroy(string $service, DeleteService $delete, MemberDirectory $members, DatabaseManager $db): Response
    {
        $member = self::owner($members);

        self::found(function () use ($delete, $db, $member, $service): void {
            try {
                $delete->handle(self::connection($db), $member->tenantId, $service, ActorKind::Staff, $member->staffId, $member->userId);
            } catch (ServiceUsedInCombos $e) {
                throw new ServiceInUse($e->combos);
            }
        });

        return response()->noContent();
    }

    /**
     * Склад комбо.
     *
     * Замінює складові комбо цілком (щонайменше дві основні чи додаткові послуги, у порядку показу). Ціну
     * й тривалість комбо не змінює. Лише для комбо й лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function comboItems(
        string $service,
        ComboItemsRequest $request,
        SetComboItems $set,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ServiceViews $views,
        DatabaseManager $db,
    ): ServiceResource {
        $member = self::owner($members);

        self::found(fn () => $set->handle(self::connection($db), $member->tenantId, $service, $request->itemIds(),
            ActorKind::Staff, $member->staffId, $member->userId));

        return new ServiceResource(self::view($views, $service), self::currency($tenants, $member));
    }

    /**
     * Додаткові послуги.
     *
     * Замінює цілком список додаткових послуг, які клієнт може обрати до основної послуги чи комбо; `[]` — без
     * додаткових. Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function addons(
        string $service,
        ServiceAddonsRequest $request,
        SetServiceAddons $set,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ServiceViews $views,
        DatabaseManager $db,
    ): ServiceResource {
        $member = self::owner($members);

        self::found(fn () => $set->handle(self::connection($db), $member->tenantId, $service, $request->addonIds(),
            ActorKind::Staff, $member->staffId, $member->userId));

        return new ServiceResource(self::view($views, $service), self::currency($tenants, $member));
    }

    /**
     * Розмовні назви.
     *
     * Замінює цілком розмовні назви послуги, за якими її впізнає голосовий агент («манік», «гелька»). Лише власник.
     *
     * @throws NotFoundHttpException
     */
    public function aliases(
        string $service,
        ServiceAliasesRequest $request,
        SetServiceAliases $set,
        MemberDirectory $members,
        TenantDirectory $tenants,
        ServiceViews $views,
        DatabaseManager $db,
    ): ServiceResource {
        $member = self::owner($members);

        self::found(fn () => $set->handle(self::connection($db), $member->tenantId, $service, $request->aliases(),
            ActorKind::Staff, $member->staffId, $member->userId));

        return new ServiceResource(self::view($views, $service), self::currency($tenants, $member));
    }

    private static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    /** Змінювати послуги студії може лише власник (у соло єдиний учасник — власник). */
    private static function owner(MemberDirectory $members): Member
    {
        $member = self::member($members);

        return (new ServicePolicy)->manage($member) ? $member : throw new AccessDeniedHttpException;
    }

    private static function currency(TenantDirectory $tenants, Member $member): string
    {
        return ($tenants->profile($member->tenantId) ?? throw new NotFoundHttpException)->currency;
    }

    private static function view(ServiceViews $views, string $serviceId): ServiceView
    {
        return $views->find($serviceId) ?? throw new NotFoundHttpException;
    }

    private static function connection(DatabaseManager $db): Connection
    {
        return $db->connection(TenantDb::CONNECTION);
    }

    /**
     * Послуги немає серед живих послуг тенанта — 404.
     */
    private static function found(Closure $action): void
    {
        try {
            $action();
        } catch (ServiceNotFound) {
            throw new NotFoundHttpException;
        }
    }
}
