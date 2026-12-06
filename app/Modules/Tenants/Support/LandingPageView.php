<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Tenants\Data\LandingImage;
use App\Modules\Tenants\Data\LandingPage;
use App\Modules\Tenants\Data\PortfolioItem;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Enums\AddressPrecision;
use App\Modules\Tenants\Enums\LandingBlock;
use App\Modules\Tenants\Enums\LandingContact;
use App\Modules\Tenants\Enums\TenantMode;
use App\Platform\Media\ImageProcessor;
use App\Platform\Support\PhoneNumber;
use NumberFormatter;

/**
 * Дані Blade-шаблону лендінгу (resources/views/public/landing.blade.php, арх. 11.7): тексти, адреси фото й посилань,
 * SEO (title, description, canonical, OG, robots) і JSON-LD NailSalon. Посилання з даних майстра потрапляють у href
 * лише з безпечною схемою (tel:, https://, viber://). Однакові для всіх відвідувачів — сторінка кешується на edge.
 */
final class LandingPageView
{
    private const array CURRENCY_SIGNS = ['UAH' => '₴'];

    /** Скільки символів опису йде в meta description. */
    private const int DESCRIPTION_LENGTH = 160;

    /**
     * @return array<string, mixed>
     */
    public static function build(LandingPage $page): array
    {
        $tenant = $page->tenant;
        $content = $page->content;
        $landingUrl = TenantLinks::landing($tenant->slug);
        $bookUrl = TenantLinks::booking($tenant->slug);
        $hero = self::image($content->hero, 1080);
        $services = $content->shows(LandingBlock::Services) ? array_map(fn (ServiceDetails $s): array => self::service($s, $tenant), $page->services) : [];
        $portfolio = $content->shows(LandingBlock::Portfolio) ? array_map(fn (PortfolioItem $item): array => self::portfolioItem($item, $tenant), $page->portfolio) : [];
        $contacts = $content->shows(LandingBlock::Contacts) ? self::contacts($page) : [];
        $about = $content->shows(LandingBlock::About) && $content->about !== null
            ? array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $content->about) ?: []), static fn (string $p): bool => $p !== ''))
            : [];

        return [
            'name' => $tenant->name,
            'headline' => $content->headline,
            'city' => $tenant->city,
            'title' => $tenant->city === null
                ? __('landing_page.title', ['name' => $tenant->name])
                : __('landing_page.title_with_city', ['name' => $tenant->name, 'city' => $tenant->city]),
            'description' => self::description($content->about, $tenant->name),
            'canonical' => $landingUrl,
            'indexable' => $page->isIndexable(),
            'ogImage' => self::ogImage($content->hero),
            'accentCss' => $page->accent->css(),
            'themeColor' => $page->accent->accent,
            'hero' => $hero === null ? null : [...$hero, 'alt' => __('landing_page.hero_alt', ['name' => $tenant->name])],
            'avatar' => ($avatar = self::image($content->avatar, 320)) === null ? null : [...$avatar, 'alt' => __('landing_page.avatar_alt', ['name' => $tenant->name])],
            'aboutHeading' => __($tenant->mode === TenantMode::Studio ? 'landing_page.about_studio' : 'landing_page.about_solo'),
            'about' => $about,
            'services' => $services,
            'portfolio' => $portfolio,
            'contacts' => $contacts,
            'bookUrl' => $bookUrl,
            'jsonLd' => self::jsonLd($page, $landingUrl, $contacts),
        ];
    }

    /** «1 год 30 хв», «45 хв», «2 год». */
    public static function duration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        $parts = [];

        if ($hours > 0) {
            $parts[] = $hours.' '.__('landing_page.hours');
        }

        if ($rest > 0 || $hours === 0) {
            $parts[] = $rest.' '.__('landing_page.minutes');
        }

        return implode(' ', $parts);
    }

    /** Копійки → «1 250 ₴» (як на сторінці запису: формат uk-UA, до 2 знаків після коми). */
    public static function money(int $amount, string $currency): string
    {
        $formatter = new NumberFormatter('uk_UA', NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);

        return $formatter->format($amount / 100).' '.(self::CURRENCY_SIGNS[$currency] ?? $currency);
    }

    /**
     * @return array{name: string, duration: string, price: string, url: string}
     */
    private static function service(ServiceDetails $service, TenantProfile $tenant): array
    {
        $price = self::money($service->priceAmount, $tenant->currency);

        return [
            'name' => $service->name,
            'duration' => self::duration($service->durationMin),
            'price' => $service->priceIsFrom ? __('landing_page.price_from', ['price' => $price]) : $price,
            'url' => TenantLinks::booking($tenant->slug).'?s='.$service->id,
        ];
    }

    /**
     * @return array{src: string, srcset: string, full: string, width: int, height: int, alt: string, caption: string|null}
     */
    private static function portfolioItem(PortfolioItem $item, TenantProfile $tenant): array
    {
        $thumb = min(640, $item->widths === [] ? 640 : max($item->widths));

        return [
            'src' => (string) LandingMedia::src($item->imageId, $item->widths, 640),
            'srcset' => LandingMedia::srcset($item->imageId, $item->widths),
            'full' => (string) LandingMedia::src($item->imageId, $item->widths, max(ImageProcessor::WIDTHS)),
            'width' => $thumb,
            'height' => (int) round($thumb * ((int) $item->height) / max(1, (int) $item->width)),
            'alt' => $item->caption ?? __('landing_page.photo_alt', ['name' => $tenant->name]),
            'caption' => $item->caption,
        ];
    }

    /**
     * @return array{src: string, srcset: string, width: int, height: int}|null
     */
    private static function image(?LandingImage $image, int $preferred): ?array
    {
        if ($image === null || ! $image->isReady() || $image->width === null || $image->height === null) {
            return null;
        }

        return [
            'src' => (string) LandingMedia::src($image->imageId, $image->widths, $preferred),
            'srcset' => LandingMedia::srcset($image->imageId, $image->widths),
            'width' => $image->width,
            'height' => $image->height,
        ];
    }

    private static function ogImage(?LandingImage $hero): ?string
    {
        if ($hero === null || ! $hero->isReady()) {
            return null;
        }

        return $hero->hasOg ? LandingMedia::url(LandingMedia::ogPath($hero->imageId)) : LandingMedia::src($hero->imageId, $hero->widths, ImageProcessor::OG_WIDTH);
    }

    private static function description(?string $about, string $name): string
    {
        $text = $about === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $about));

        if ($text === '') {
            return (string) __('landing_page.description', ['name' => $name]);
        }

        return mb_strlen($text) <= self::DESCRIPTION_LENGTH ? $text : rtrim(mb_substr($text, 0, self::DESCRIPTION_LENGTH - 1)).'…';
    }

    /**
     * Видимі контакти з профілю в порядку лендінгу; без значення — не показуються.
     *
     * @return list<array{kind: string, label: string, text: string, href: string|null, external: bool, note: string|null, map: string|null}>
     */
    private static function contacts(LandingPage $page): array
    {
        $tenant = $page->tenant;
        $result = [];

        foreach ($page->content->contactOrder() as $entry) {
            if (! $entry['visible']) {
                continue;
            }

            $contact = match ($entry['kind']) {
                LandingContact::Phone => $tenant->contacts->phone === null ? null : [
                    'label' => (string) __('landing_page.contact_phone'),
                    'text' => PhoneNumber::formatInternational($tenant->contacts->phone),
                    'href' => 'tel:'.$tenant->contacts->phone,
                    'external' => false,
                ],
                LandingContact::Address => self::address($tenant),
                LandingContact::Instagram => $tenant->contacts->instagramUsername === null ? null : [
                    'label' => (string) __('landing_page.contact_instagram'),
                    'text' => '@'.$tenant->contacts->instagramUsername,
                    'href' => $tenant->contacts->instagramUrl(),
                    'external' => true,
                ],
                // Бот майстра — з етапу 2 (channel_accounts); до того контакту немає.
                LandingContact::Telegram => null,
                LandingContact::Viber => $tenant->contacts->viberUrl === null || preg_match('#^(viber://|https://)#i', $tenant->contacts->viberUrl) !== 1 ? null : [
                    'label' => (string) __('landing_page.contact_viber'),
                    'text' => (string) __('landing_page.viber_link'),
                    'href' => $tenant->contacts->viberUrl,
                    'external' => true,
                ],
            };

            if ($contact !== null) {
                $result[] = ['kind' => $entry['kind']->value, 'note' => null, 'map' => null, ...$contact];
            }
        }

        return $result;
    }

    /**
     * Адреса з посиланням на карту (арх. 11.7). Точність «район» [П]: лише місто й примітка — точну адресу майстер
     * повідомить після запису, на карту не посилаємось.
     *
     * @return array{label: string, text: string, href: null, external: bool, note: string|null, map: string|null}|null
     */
    private static function address(TenantProfile $tenant): ?array
    {
        $district = $tenant->addressPrecision === AddressPrecision::District;
        $text = $district
            ? $tenant->city
            : implode(', ', array_filter([$tenant->address, $tenant->city], static fn (?string $part): bool => $part !== null && $part !== ''));

        if ($text === null || $text === '') {
            return null;
        }

        $query = $tenant->lat !== null && $tenant->lng !== null ? $tenant->lat.','.$tenant->lng : $text;

        return [
            'label' => (string) __('landing_page.contact_address'),
            'text' => $text,
            'href' => null,
            'external' => true,
            'note' => $district ? (string) __('landing_page.address_district_note') : null,
            'map' => $district ? null : 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($query),
        ];
    }

    /**
     * JSON-LD NailSalon (арх. 11.7): назва, адреса (з точністю, яку обрав майстер), телефон (якщо публічний і
     * показаний), фото, sameAs (Instagram) і пропозиції з цінами в UAH. Екранування для <script> — JSON_HEX_*.
     *
     * @param  list<array{kind: string}>  $contacts  видимі контакти
     */
    private static function jsonLd(LandingPage $page, string $url, array $contacts): string
    {
        $tenant = $page->tenant;
        $shown = array_column($contacts, 'kind');
        $district = $tenant->addressPrecision === AddressPrecision::District;
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'NailSalon',
            'name' => $tenant->name,
            'url' => $url,
        ];

        if ($page->content->about !== null) {
            $data['description'] = self::description($page->content->about, $tenant->name);
        }

        if (($image = self::ogImage($page->content->hero)) !== null) {
            $data['image'] = $image;
        }

        if (in_array(LandingContact::Phone->value, $shown, true) && $tenant->contacts->phone !== null) {
            $data['telephone'] = $tenant->contacts->phone;
        }

        if (in_array(LandingContact::Address->value, $shown, true) && $tenant->city !== null) {
            $data['address'] = array_filter([
                '@type' => 'PostalAddress',
                'streetAddress' => $district ? null : $tenant->address,
                'addressLocality' => $tenant->city,
                'addressCountry' => 'UA',
            ], static fn (?string $value): bool => $value !== null);

            if (! $district && $tenant->lat !== null && $tenant->lng !== null) {
                $data['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $tenant->lat, 'longitude' => (float) $tenant->lng];
            }
        }

        if (in_array(LandingContact::Instagram->value, $shown, true) && ($instagram = $tenant->contacts->instagramUrl()) !== null) {
            $data['sameAs'] = [$instagram];
        }

        if ($page->services !== [] && $page->content->shows(LandingBlock::Services)) {
            $data['makesOffer'] = array_map(static fn (ServiceDetails $service): array => [
                '@type' => 'Offer',
                'itemOffered' => ['@type' => 'Service', 'name' => $service->name],
                'price' => number_format($service->priceAmount / 100, 2, '.', ''),
                'priceCurrency' => $tenant->currency,
            ], $page->services);
        }

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    }
}
