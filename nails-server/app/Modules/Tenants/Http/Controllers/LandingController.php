<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Actions\PublishLanding;
use App\Modules\Tenants\Actions\SetLandingPhoto;
use App\Modules\Tenants\Actions\UpdateLandingDraft;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Enums\LandingPhoto;
use App\Modules\Tenants\Http\Requests\LandingPhotoRequest;
use App\Modules\Tenants\Http\Requests\UpdateLandingRequest;
use App\Modules\Tenants\Http\Resources\LandingResource;
use App\Modules\Tenants\Policies\TenantPolicy;
use App\Modules\Tenants\Support\LandingViews;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Лендінг майстра в API майстра (арх. 7.4, 11.7): чернетка, фото обкладинки й аватара, публікація. Бачать усі
 * учасники тенанта, змінює й публікує власник (майстру студії — 403). Тенант — завжди тенант токена.
 */
#[Group('Landing')]
final class LandingController
{
    /**
     * Чернетка лендінгу.
     *
     * Колір акценту (з переліком пресетів), підзаголовок, опис, обкладинка й аватар (зі станом обробки), контакти й
     * послуги в порядку показу, видимість блоків, індексація, а також коли лендінг публікували й чи є неопубліковані
     * зміни. Публічну сторінку змінює лише публікація.
     */
    public function show(MemberDirectory $members, TenantDirectory $tenants, LandingViews $views): LandingResource
    {
        return self::state($tenants, $views, self::member($members));
    }

    /**
     * Змінити чернетку.
     *
     * Лише власник. Замінює всю редаговану частину: колір акценту, підзаголовок, опис, контакти й послуги (порядок і
     * показ), блоки, індексацію — тож передавайте всі поля (тексти можна `null`). Фото не змінюються. Відповідь — нова
     * чернетка. Сторінка зміниться лише після публікації.
     */
    public function update(UpdateLandingRequest $request, UpdateLandingDraft $update, MemberDirectory $members, TenantDirectory $tenants, LandingViews $views, DatabaseManager $db): LandingResource
    {
        $member = self::owner($members);
        $update->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, $request->content(), ActorKind::Staff, $member->staffId, $member->userId);

        return self::state($tenants, $views, $member);
    }

    /**
     * Опублікувати лендінг.
     *
     * Лише власник. Чернетка стає сторінкою `example.ua/{slug}` (кеш сторінок оновлюється за хвилину). Фото, що ще
     * обробляються, з'являться на сторінці, щойно будуть готові.
     */
    public function publish(PublishLanding $publish, MemberDirectory $members, TenantDirectory $tenants, LandingViews $views, DatabaseManager $db): LandingResource
    {
        $member = self::owner($members);
        $publish->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, ActorKind::Staff, $member->staffId, $member->userId);

        return self::state($tenants, $views, $member);
    }

    /**
     * Завантажити обкладинку чи аватар.
     *
     * Лише власник. `photo` у шляху — `hero` (обкладинка; з неї ще й картинка для соцмереж 1200×630) або `avatar`.
     * Multipart з полем `photo`: JPEG, PNG або WebP до 8 МБ, від 320 до 6000 пікселів по кожній стороні. Фото
     * потрапляє в чернетку зі станом `processing`; за кілька секунд стає `ready` (метадані й GPS вирізано). Відповідь —
     * чернетка, 201.
     */
    public function storePhoto(string $photo, LandingPhotoRequest $request, SetLandingPhoto $set, MemberDirectory $members, TenantDirectory $tenants, LandingViews $views, DatabaseManager $db): JsonResponse
    {
        $member = self::owner($members);
        $set->handle($db->connection(TenantDb::CONNECTION), $member->tenantId, LandingPhoto::from($photo), $request->contents(), ActorKind::Staff, $member->staffId, $member->userId);

        return self::state($tenants, $views, $member)->response()->setStatusCode(201);
    }

    /**
     * Прибрати обкладинку чи аватар із чернетки.
     *
     * Лише власник. Відповідь — чернетка.
     */
    public function destroyPhoto(string $photo, SetLandingPhoto $set, MemberDirectory $members, TenantDirectory $tenants, LandingViews $views, DatabaseManager $db): LandingResource
    {
        $member = self::owner($members);
        $set->remove($db->connection(TenantDb::CONNECTION), $member->tenantId, LandingPhoto::from($photo), ActorKind::Staff, $member->staffId, $member->userId);

        return self::state($tenants, $views, $member);
    }

    private static function state(TenantDirectory $tenants, LandingViews $views, Member $member): LandingResource
    {
        $profile = $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;

        return new LandingResource($views->state($profile));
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
