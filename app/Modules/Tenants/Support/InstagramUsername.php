<?php

namespace App\Modules\Tenants\Support;

/**
 * Ім'я в Instagram для tenants.contacts.instagram_username (арх. 7.4): `^[A-Za-z0-9._]{1,30}$`. Майстер може вставити
 * і посилання на профіль — сервер виділить ім'я: «olena.nails», «@olena.nails», «instagram.com/olena.nails»,
 * «https://www.instagram.com/olena.nails/?igsh=…», «instagram.com/stories/olena.nails/123». Посилання на допис чи
 * рілс (/p/, /reel/…) ім'я профілю не містить — його відхилено. Зберігається в нижньому регістрі: Instagram
 * не розрізняє регістр імен.
 */
final class InstagramUsername
{
    public const string PATTERN = '/^[A-Za-z0-9._]{1,30}$/D';

    private const array HOSTS = ['instagram.com', 'www.instagram.com', 'm.instagram.com', 'instagr.am', 'www.instagr.am'];

    /** Перший сегмент шляху, після якого йде не профіль. */
    private const array NOT_PROFILES = ['p', 'reel', 'reels', 'tv', 'explore', 'accounts', 'direct', 'about', 'legal'];

    /**
     * Ім'я профілю або null, якщо з введеного його не виділити.
     */
    public static function fromInput(string $input): ?string
    {
        $value = trim($input);

        if ($value === '' || mb_strlen($value) > 255) {
            return null;
        }

        $name = ltrim($value, '@');

        if (preg_match(self::PATTERN, $name) === 1) {
            return strtolower($name);
        }

        return self::fromUrl($value);
    }

    private static function fromUrl(string $value): ?string
    {
        if (preg_match('#^https?://#i', $value) !== 1) {
            $value = 'https://'.$value;
        }

        $parts = parse_url($value);

        if (! is_array($parts) || ! isset($parts['host']) || ! in_array(strtolower($parts['host']), self::HOSTS, true)) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), fn (string $s): bool => $s !== ''));
        $first = strtolower($segments[0] ?? '');

        $name = match (true) {
            $first === 'stories' => $segments[1] ?? '',
            in_array($first, self::NOT_PROFILES, true) => '',
            default => $segments[0] ?? '',
        };

        $name = ltrim($name, '@');

        return preg_match(self::PATTERN, $name) === 1 ? strtolower($name) : null;
    }
}
