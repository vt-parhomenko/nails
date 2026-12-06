<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Tenants\Support\LandingPageView;
use App\Modules\Tenants\Support\LandingViews;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /{slug} — лендінг майстра (арх. 11.2, 11.3, 11.7, задача 1.3.1): Blade без JS, крім лайтбоксу портфоліо.
 * Тенант — за slug (tenant.slug:redirect: старий slug — 301 на поточний), без сесії й cookies (група public).
 *
 * HTML однаковий для всіх відвідувачів і кешується на edge (`Cache-Control: public, s-maxage=3600`, арх. 11.3); purge —
 * після публікації, змін профілю, послуг, майстрів і портфоліо (Listeners\PurgeTenantPages). До першої публікації
 * сторінка показує типовий вигляд (профіль, послуги, контакти) з noindex; ненадійний для пошуку — теж noindex.
 */
final class LandingPageController
{
    public function __invoke(TenantContext $context, LandingViews $views): Response
    {
        $page = $views->page($context->requireTenantId()) ?? throw new NotFoundHttpException;
        $response = response()->view('public.landing', LandingPageView::build($page));

        if (! $page->isIndexable()) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }
}
