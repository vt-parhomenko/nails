<?php

namespace App\Platform\Http\Csp;

use Illuminate\Container\Attributes\Scoped;

/**
 * Content-Security-Policy публічних сторінок (арх. 11.2, 11.3; задача 1.3.4): лендінг, запис, керування записом.
 *
 * Inline-код дозволяється лише хешем того самого рядка, який сторінка вставляє в HTML: стиль акценту майстра
 * (AccentTokens::css()) і скрипт лайтбоксу лендінгу. Не nonce, бо HTML /{slug} і /{slug}/book кешується на edge на
 * годину (арх. 11.3): nonce у кешованій сторінці однаковий для всіх відвідувачів і нічого не захищає, а хеш сталого
 * серверного рядка однаково правильний і в кеші, і без нього. Контроль «що саме хешується» — у коді контролерів, а не
 * в розборі HTML, тож упроваджений у сторінку скрипт дозволу не отримає.
 *
 * Дані острівців і JSON-LD — <script type="application/json|ld+json">: це блоки даних, вони не виконуються, і CSP
 * їх не блокує. JS і CSS — з того самого origin (/build), Turnstile — скрипт і iframe з challenges.cloudflare.com
 * (арх. 7.9). frame-ancestors 'none' — сторінки не вбудовуються в чужі фрейми (виняток для /{slug}/tg додасть 2.4.2).
 *
 * Scoped: хеші збирає кожен запит окремо (Octane скидає scoped-екземпляри між запитами).
 */
#[Scoped]
final class ContentSecurityPolicy
{
    /** Turnstile Cloudflare (арх. 7.9): api.js і iframe віджета. */
    public const string TURNSTILE_ORIGIN = 'https://challenges.cloudflare.com';

    /** @var array<string, true> */
    private array $scriptHashes = [];

    /** @var array<string, true> */
    private array $styleHashes = [];

    /** Почати запит з порожніми хешами (middleware, на випадок спільного екземпляра поза Octane). */
    public function reset(): void
    {
        $this->scriptHashes = [];
        $this->styleHashes = [];
    }

    /** Дозволити inline-<script> з саме цим вмістом; повертає вміст для вставки в HTML. */
    public function inlineScript(string $code): string
    {
        $this->scriptHashes[self::hash($code)] = true;

        return $code;
    }

    /** Дозволити inline-<style> з саме цим вмістом; повертає вміст для вставки в HTML. */
    public function inlineStyle(string $css): string
    {
        $this->styleHashes[self::hash($css)] = true;

        return $css;
    }

    public function header(): string
    {
        $directives = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", self::TURNSTILE_ORIGIN, ...array_keys($this->scriptHashes)],
            'style-src' => ["'self'", ...array_keys($this->styleHashes)],
            'img-src' => ["'self'", 'data:'],
            'font-src' => ["'self'"],
            'connect-src' => ["'self'"],
            'frame-src' => [self::TURNSTILE_ORIGIN],
            'object-src' => ["'none'"],
            'base-uri' => ["'none'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'none'"],
        ];

        return implode('; ', array_map(
            static fn (string $name, array $sources): string => $name.' '.implode(' ', $sources),
            array_keys($directives),
            $directives,
        ));
    }

    /** Джерело хешу CSP: 'sha256-<base64>' від байтів UTF-8 рядка, як їх рахує браузер. */
    public static function hash(string $content): string
    {
        return "'sha256-".base64_encode(hash('sha256', $content, true))."'";
    }
}
