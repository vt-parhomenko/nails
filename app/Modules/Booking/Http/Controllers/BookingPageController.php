<?php

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Http\Resources\BookingPageBootstrap;
use App\Modules\Booking\Support\BookingPageQuery;
use App\Platform\Http\Csp\ContentSecurityPolicy;
use App\Platform\Support\PhoneNumber;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /{slug}/book — сторінка запису v0 (арх. 11.2–11.4, задача 1.1.7): Blade з bootstrap-JSON і острівцем Preact
 * (resources/js/booking). Тенант — за slug (tenant.slug), без сесії й cookies (група public, routes/public.php).
 *
 * HTML однаковий для всіх відвідувачів і кешується на edge (`Cache-Control: public, s-maxage=3600`, арх. 11.3):
 * у ньому немає нічого персонального й нічого живого — вільні дні й вікна острівець бере з публічного API.
 */
final class BookingPageController
{
    public function __invoke(TenantContext $context, BookingPageQuery $query, ContentSecurityPolicy $csp): View
    {
        $page = $query->forTenant($context->requireTenantId()) ?? throw new NotFoundHttpException;
        $contacts = $page->tenant->contacts;

        return view('public.book', [
            'tenantName' => $page->tenant->name,
            'description' => $page->tenant->city === null || trim($page->tenant->city) === ''
                ? __('booking_page.description', ['name' => $page->tenant->name])
                : __('booking_page.description_with_city', ['name' => $page->tenant->name, 'city' => $page->tenant->city]),
            // Акцент майстра з опублікованого лендінгу (арх. 11.7): перевизначає --accent* з resources/css/public.css.
            // Inline-стиль, тож CSP дозволяє його хешем саме цього рядка (задача 1.3.4).
            'accentCss' => $csp->inlineStyle($page->accent->css()),
            'themeColor' => $page->accent->accent,
            'bookable' => $page->isBookable(),
            'bootstrapId' => BookingPageBootstrap::ELEMENT_ID,
            'bootstrapJson' => $page->isBookable() ? BookingPageBootstrap::json($page) : null,
            // Текст згоди — у діалозі за посиланням біля чекбокса: саме цей текст (rendered_sha256) фіксує client_consents.
            // Реквізити тенанта в ньому вводить оператор, тож HTML у Markdown екранується.
            'consentHtml' => $page->consent === null ? null : Str::markdown($page->consent->text, [
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
            ]),
            // Публічні контакти — для сторінки без онлайн-запису («зв'яжіться з майстром», арх. 4.2).
            'contacts' => [
                'phone' => $contacts->phone,
                'phone_display' => $contacts->phone === null ? null : PhoneNumber::formatInternational($contacts->phone),
                'instagram_username' => $contacts->instagramUsername,
                'instagram_url' => $contacts->instagramUrl(),
                'viber_url' => self::linkOrNull($contacts->viberUrl),
            ],
        ]);
    }

    /**
     * Посилання з даних тенанта йде в href лише зі схемою viber:// чи https:// (javascript: тощо — ні).
     */
    private static function linkOrNull(?string $url): ?string
    {
        return $url !== null && preg_match('#^(viber://|https://)#i', $url) === 1 ? $url : null;
    }
}
