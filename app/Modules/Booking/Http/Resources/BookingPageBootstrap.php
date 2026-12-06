<?php

namespace App\Modules\Booking\Http\Resources;

use App\Modules\Booking\Data\BookingPage;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Tenants\Data\StaffMember;
use LogicException;

/**
 * Bootstrap-JSON острівця запису (арх. 7.5 «Bootstrap», 11.4; задача 1.1.7): вбудовується в HTML /{slug}/book
 * елементом <script type="application/json" id="booking-bootstrap">, окремого запиту немає. Форму розбирає
 * resources/js/booking/bootstrap.ts — поля міняються разом.
 *
 * Лише дані, однакові для всіх відвідувачів: сторінка кешується на edge (арх. 11.3). Вільні дні й вікна острівець
 * бере з публічного API (`api_url`) — вони живі.
 */
final class BookingPageBootstrap
{
    /** id елемента з JSON у HTML. */
    public const string ELEMENT_ID = 'booking-bootstrap';

    /** Безпечне вбудовування в <script>: <, >, &, лапки — як \u00XX, тож «</script>» у назві послуги нічого не зламає. */
    private const int JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @return array<string, mixed>
     */
    public static function toArray(BookingPage $page): array
    {
        if (! $page->isBookable() || $page->window === null || $page->consent === null) {
            throw new LogicException('Bootstrap is built only for a page that accepts online bookings.');
        }

        $siteKey = config('services.turnstile.site_key');

        return [
            // Відносний шлях: сторінка й публічний API на одному origin (арх. 7.2; вимога Mini App).
            'api_url' => '/api/public/v1/'.$page->tenant->slug,
            'tenant' => [
                'name' => $page->tenant->name,
                'timezone' => $page->tenant->timezone,
                'currency' => $page->tenant->currency,
            ],
            'services' => array_map(static fn (ServiceDetails $service): array => [
                'id' => $service->id,
                'name' => $service->name,
                'duration_min' => $service->durationMin,
                // Ціна в копійках.
                'price_amount' => $service->priceAmount,
                'price_is_from' => $service->priceIsFrom,
            ], $page->services),
            'staff' => array_map(static fn (StaffMember $staff): array => [
                'id' => $staff->id,
                'display_name' => $staff->displayName,
            ], $page->staff),
            'rules' => [
                'min_lead_minutes' => $page->window->minLeadMinutes,
                'horizon_days' => $page->window->horizonDays,
            ],
            // Версія тексту, з яким погоджується клієнт (consent.document_version у POST /bookings).
            'consent' => ['version' => $page->consent->version],
            'phone' => ['operator_codes' => self::operatorCodes()],
            'turnstile' => ['site_key' => is_string($siteKey) && $siteKey !== '' ? $siteKey : null],
        ];
    }

    public static function json(BookingPage $page): string
    {
        return json_encode(self::toArray($page), self::JSON_FLAGS);
    }

    /**
     * @return list<string>
     */
    private static function operatorCodes(): array
    {
        $codes = config('booking.mobile_operator_codes');

        return is_array($codes) ? array_values(array_filter($codes, is_string(...))) : [];
    }
}
