<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Booking\Enums\ReferralSource;

/**
 * Публічні адреси сторінок тенанта на хості example.ua (арх. 7.2, 11.3): база — PUBLIC_BASE_URL
 * (config('app.public_url')), далі slug. Єдине місце, звідки беруться посилання «Поділитись» (GET /tenant/share)
 * і переліки сторінок для purge після змін профілю, послуг і правил запису.
 */
final class TenantLinks
{
    /** Лендінг /{slug} (1.3.1). */
    public static function landing(string $slug): string
    {
        return self::base().'/'.$slug;
    }

    /**
     * Сторінка запису /{slug}/book з міткою джерела: src потрапляє в appointments.referral_src і статистику (арх. 7.4).
     */
    public static function booking(string $slug, ?ReferralSource $source = null): string
    {
        return self::landing($slug).'/book'.($source === null ? '' : '?src='.$source->value);
    }

    /**
     * Сторінки, у HTML яких є профіль тенанта (назва, адреса, контакти): лендінг, запис, вхід Mini App і політика
     * з реквізитами (назва замість юридичної, якщо та не задана). Кеш сторінки запису ігнорує s і src (арх. 11.3),
     * тож достатньо адрес без параметрів.
     *
     * @return list<string>
     */
    public static function pagesWithProfile(string $slug): array
    {
        $landing = self::landing($slug);

        return [$landing, $landing.'/book', $landing.'/tg', $landing.'/privacy'];
    }

    /**
     * Сторінки, у HTML яких є послуги (bootstrap сторінки запису, блок послуг лендінгу, вхід Mini App) — purge після
     * ServicesChanged (арх. 11.3).
     *
     * @return list<string>
     */
    public static function pagesWithServices(string $slug): array
    {
        $landing = self::landing($slug);

        return [$landing, $landing.'/book', $landing.'/tg'];
    }

    /**
     * Сторінки, у HTML яких є правила запису (мінімальний час і горизонт у bootstrap): запис і вхід Mini App — purge
     * після BookingRulesChanged (арх. 11.3). Лендінг правил не показує.
     *
     * @return list<string>
     */
    public static function pagesWithBookingRules(string $slug): array
    {
        $landing = self::landing($slug);

        return [$landing.'/book', $landing.'/tg'];
    }

    /**
     * Сторінки з опублікованим лендінгом: сам лендінг, а також запис і вхід Mini App — у них акцент лендінгу
     * (арх. 11.7). Purge після LandingPublished разом із /sitemap.xml (арх. 11.3).
     *
     * @return list<string>
     */
    public static function pagesWithLanding(string $slug): array
    {
        $landing = self::landing($slug);

        return [$landing, $landing.'/book', $landing.'/tg'];
    }

    /** Карта сайту з опублікованими лендінгами (арх. 11.3, 11.7). */
    public static function sitemap(): string
    {
        return self::base().'/sitemap.xml';
    }

    private static function base(): string
    {
        return rtrim((string) config('app.public_url'), '/');
    }
}
