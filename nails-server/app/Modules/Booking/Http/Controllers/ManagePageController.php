<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Http\Resources\ManagePageBootstrap;
use App\Modules\Booking\Support\ManagedAppointments;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Tenants\Contracts\LandingDirectory;
use App\Platform\Http\Csp\ContentSecurityPolicy;
use App\Platform\Tenancy\Middleware\TenantFromManageCode;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /b/{code} — керування записом за посиланням (арх. 11.5; задача 1.3.3): Blade з bootstrap-JSON і острівцем Preact
 * (resources/js/booking/manage.tsx) — деталі, «Змінити час» (крок вибору часу з тими самими правилами) і «Скасувати».
 *
 * Тенант і запис — за кодом (tenant.manage_code), без сесії й cookies (група public). Сторінка персональна, тож
 * secret.url: no-store, Referrer-Policy: no-referrer, noindex (заголовки й meta).
 */
final class ManagePageController
{
    public function __invoke(Request $request, string $code, TenantContext $context, ManagedAppointments $appointments, BookingRules $rules, LandingDirectory $landing, ContentSecurityPolicy $csp): View
    {
        $tenantId = $context->requireTenantId();
        $appointment = $appointments->find($tenantId, TenantFromManageCode::appointmentId($request)) ?? throw new NotFoundHttpException;
        $accent = $landing->accent($tenantId);

        return view('public.manage', [
            'tenantName' => $appointment->tenantName,
            // Акцент майстра з опублікованого лендінгу (арх. 11.7), як на сторінці запису.
            'accentCss' => $csp->inlineStyle($accent->css()),
            'themeColor' => $accent->accent,
            'bootstrapId' => ManagePageBootstrap::ELEMENT_ID,
            'bootstrapJson' => ManagePageBootstrap::json($appointment, $code, $rules->clientWindow()->horizonDays ?? 0, $request),
        ]);
    }
}
