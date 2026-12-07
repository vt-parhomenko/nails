<?php

namespace App\Platform\Security;

use App\Platform\Support\PhoneNumber;
use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Процесор Monolog, що маскує ПД і секрети в журналах (арх. 14.5, загальний критерій 7 плану).
 *
 * Маскує в повідомленні, контексті й extra (рекурсивно, включно з повідомленнями винятків):
 * - токени доступу: «Bearer …», токени Sanctum «<uuid>|<секрет>», JWT;
 * - токени Telegram-ботів (\d{5,}:[A-Za-z0-9_-]{30,} будь-де, не лише в /bot<token>/, арх. 13.2.1);
 * - код посилання керування записом у шляху /b/{code} (задача 1.3.3): адреса з ним дає доступ до запису;
 * - українські телефони — до маски «+380*****1234» (PhoneNumber::mask);
 * - значення чутливих ключів контексту (token, password, authorization, cookie, secret, init_data, коди входу…);
 * - значення рядка й ключа в DETAIL помилок PostgreSQL і значення, яке PostgreSQL не зміг розібрати.
 *
 * Виняток у контексті замінюється масивом (клас, замасковане повідомлення, файл:рядок, стек без аргументів,
 * попередній виняток), бо змінити повідомлення самого об'єкта не можна. QueryException описується SQL із
 * плейсхолдерами, без значень параметрів (і в зведенні, і в повідомленні запису). Імена клієнтів регулярним
 * виразом не розпізнати, тож тексти повідомлень і промпти в журнал не пишуться взагалі (арх. 14.5).
 *
 * Підключено до каналів журналу в config/logging.php (tap RedactSecretsInLogs) і до Sentry (SentryScrubber у before_send
 * і before_breadcrumb, задача 2.1.1).
 */
final class SecretRedactor implements ProcessorInterface
{
    public const string REDACTED = '[redacted]';

    /** Ключі, значення яких маскуються повністю (порівняння без регістру). */
    private const array SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'token', 'access_token', 'refresh_token', 'plain_text_token', 'plaintexttoken',
        'authorization', 'cookie', 'set-cookie', 'secret', 'client_secret', 'webhook_secret', 'api_key', 'apikey',
        'init_data', 'initdata', 'login_code', 'otp', 'code_hash', 'credentials', 'x-telegram-bot-api-secret-token',
    ];

    /** Ключі, значення яких маскуються, якщо схожі на одноразовий код (4–8 цифр). */
    private const array CODE_KEYS = ['code', 'otp_code', 'verification_code'];

    /** Найглибша вкладеність контексту, яку обходимо. */
    private const int MAX_DEPTH = 8;

    public function __invoke(LogRecord $record): LogRecord
    {
        $message = $record->message;
        $exception = $record->context['exception'] ?? null;

        // Обробник винятків Laravel пише повідомлення винятку повідомленням запису; для QueryException замінюємо
        // його тим самим описом без значень параметрів, що й у зведенні винятку.
        if ($exception instanceof Throwable && $message === $exception->getMessage()) {
            $message = self::throwableMessage($exception);
        }

        return $record->with(
            message: self::redactString($message),
            context: self::redactArray($record->context, 0),
            extra: self::redactArray($record->extra, 0),
        );
    }

    public static function redactString(string $value): string
    {
        $patterns = [
            // PostgreSQL повторює в DETAIL значення рядка чи ключа («Failing row contains (…)», «Key (…)=(…) already
            // exists»). Ролі nails_app під RLS сервер їх не показує, а nails_ops (BYPASSRLS) і на глобальних
            // таблицях — показує. Інші DETAIL (діагностика дедлоків тощо) лишаються.
            '/\bDETAIL:\s+(?:Failing row contains|Key \()[^\n]*?(?=\s\(Connection: |\R|$)/' => 'DETAIL:  '.self::REDACTED,
            // Значення, яке PostgreSQL не зміг розібрати: «invalid input syntax for type uuid: "…"».
            '/(invalid input (?:syntax|value) for (?:type|enum) [^:\n]+): "(?:[^"]|"")*"/' => '$1: "'.self::REDACTED.'"',
            // Authorization: Bearer <що завгодно>
            '/\bBearer\s+[^\s"\',;]+/i' => 'Bearer '.self::REDACTED,
            // Токен Sanctum «<uuid>|<секрет>»
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\|[A-Za-z0-9]{20,}/i' => self::REDACTED,
            // JWT (Mercure, Cloudflare Access): три base64url-частини, перша — заголовок {"…
            '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/' => self::REDACTED,
            // Токен Telegram-бота — і окремо, і в шляху Bot API (/bot<токен>/getMe: межі слова перед цифрами там немає)
            '/(?<!\d)\d{5,}:[A-Za-z0-9_-]{30,}/' => self::REDACTED,
            // Код посилання керування записом: /b/{code}, /api/public/v1/b/{code}/… (12 символів [A-Za-z0-9])
            '#/b/[A-Za-z0-9]{12}(?![A-Za-z0-9])#' => '/b/'.self::REDACTED,
        ];

        $value = (string) preg_replace(array_keys($patterns), array_values($patterns), $value);

        // Українські телефони: +380…, 380…, 0XX… з пробілами, дефісами чи дужками між групами.
        return (string) preg_replace_callback(
            '/(?<![\d+])(?:\+?380|0)[\s\-()]*\d{2}[\s\-()]*\d{3}[\s\-]*\d{2}[\s\-]*\d{2}(?!\d)/',
            static fn (array $m): string => PhoneNumber::mask($m[0]),
            $value,
        );
    }

    /**
     * Те саме маскування для масиву поза журналом (скрабер Sentry, арх. 13.2.1): чутливі ключі, токени, телефони.
     *
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    public static function redactValues(array $values): array
    {
        return self::redactArray($values, 0);
    }

    /** Одне значення з його ключем (метадані breadcrumb Sentry): чутливий ключ маскується повністю. */
    public static function redactEntry(?string $key, mixed $value): mixed
    {
        return self::redactValue($key, $value, 0);
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function redactArray(array $values, int $depth): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            $result[$key] = self::redactValue(is_string($key) ? $key : null, $value, $depth);
        }

        return $result;
    }

    private static function redactValue(?string $key, mixed $value, int $depth): mixed
    {
        $normalizedKey = $key === null ? null : strtolower($key);

        if ($normalizedKey !== null && in_array($normalizedKey, self::SENSITIVE_KEYS, true) && $value !== null && $value !== '') {
            return self::REDACTED;
        }

        if ($normalizedKey !== null && in_array($normalizedKey, self::CODE_KEYS, true)
            && (is_string($value) || is_int($value)) && preg_match('/^\d{4,8}$/D', (string) $value) === 1) {
            return self::REDACTED;
        }

        return match (true) {
            is_string($value) => self::redactString($value),
            $value instanceof Throwable => self::redactThrowable($value, $depth),
            is_array($value) => $depth >= self::MAX_DEPTH ? self::REDACTED : self::redactArray($value, $depth + 1),
            default => $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function redactThrowable(Throwable $e, int $depth): array
    {
        $trace = [];

        foreach ($e->getTrace() as $frame) {
            if (isset($frame['file'])) {
                $trace[] = $frame['file'].':'.($frame['line'] ?? 0);
            }
        }

        $result = [
            'class' => $e::class,
            'message' => self::redactString(self::throwableMessage($e)),
            'code' => $e->getCode(),
            'file' => $e->getFile().':'.$e->getLine(),
            'trace' => $trace,
        ];

        if ($e->getPrevious() !== null && $depth < self::MAX_DEPTH) {
            $result['previous'] = self::redactThrowable($e->getPrevious(), $depth + 1);
        }

        return $result;
    }

    /**
     * Повідомлення винятку без значень параметрів SQL.
     *
     * QueryException підставляє значення в SQL свого повідомлення, якщо з'єднання не має
     * mask_bindings_in_exception_messages (config/database.php його вмикає, але процесор не покладається на це):
     * збираємо повідомлення заново з помилки драйвера й SQL із плейсхолдерами.
     */
    private static function throwableMessage(Throwable $e): string
    {
        if (! $e instanceof QueryException) {
            return $e->getMessage();
        }

        $driverMessage = $e->getPrevious()?->getMessage() ?? 'SQLSTATE['.$e->getCode().']';

        return $driverMessage.' (Connection: '.$e->getConnectionName().', SQL: '.$e->getSql().')';
    }
}
