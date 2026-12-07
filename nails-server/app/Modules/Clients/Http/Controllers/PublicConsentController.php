<?php

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Contracts\ConsentTexts;
use App\Modules\Clients\Http\Resources\ConsentResource;
use App\Platform\Tenancy\TenantContext;
use Dedoc\Scramble\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/public/v1/{slug}/consent (арх. 7.5, 15.2).
 */
#[Group('Public booking')]
final class PublicConsentController
{
    /**
     * Текст згоди на обробку ПД.
     *
     * Поточна версія тексту згоди з реквізитами майстра. Сторінка запису показує його за посиланням біля чекбокса
     * й передає `version` у `POST /bookings`. 404 — текст ще не опубліковано (онлайн-запис недоступний).
     *
     * @unauthenticated
     */
    public function __invoke(TenantContext $context, ConsentTexts $consents): ConsentResource
    {
        $consent = $consents->currentForBooking($context->requireTenantId()) ?? throw new NotFoundHttpException;

        return new ConsentResource($consent);
    }
}
