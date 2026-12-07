<?php

namespace App\Platform\Security;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Stacktrace;

/**
 * Скрабер Sentry (арх. 13.2.1, 14.5; задача 2.1.1): те саме маскування SecretRedactor, що й у журналах, для подій
 * (before_send) і breadcrumbs (before_breadcrumb) — config/sentry.php.
 *
 * Маскуються токени ботів (зокрема в URL Bot API …/bot<токен>/…), Bearer і токени Sanctum, JWT, код посилання
 * керування /b/{code}, телефони й значення чутливих ключів (authorization, cookie, secret, init_data, credentials…):
 * у повідомленні й винятках, аргументах кадрів стека, запиті (URL, заголовки, cookies, тіло), extra, contexts, тегах,
 * назві транзакції й метаданих breadcrumbs (URL HTTP-запитів теж). IP й email користувача не надсилаються
 * (send_default_pii = false, і тут — ще раз).
 *
 * Обидва методи статичні: config:cache зберігає їх як масив [клас, метод], а не замикання.
 */
final class SentryScrubber
{
    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        $message = $event->getMessage();

        if ($message !== null) {
            $formatted = $event->getMessageFormatted();
            $event->setMessage(
                SecretRedactor::redactString($message),
                SecretRedactor::redactValues($event->getMessageParams()),
                $formatted === null ? null : SecretRedactor::redactString($formatted),
            );
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(SecretRedactor::redactString($exception->getValue()));
            self::scrubStacktrace($exception->getStacktrace());
        }

        self::scrubStacktrace($event->getStacktrace());

        $event->setRequest(SecretRedactor::redactValues($event->getRequest()));
        $event->setExtra(SecretRedactor::redactValues($event->getExtra()));

        foreach ($event->getContexts() as $name => $data) {
            $event->setContext($name, SecretRedactor::redactValues($data));
        }

        $event->setTags(array_map(
            static fn (string $value): string => SecretRedactor::redactString($value),
            $event->getTags(),
        ));

        $transaction = $event->getTransaction();

        if ($transaction !== null) {
            $event->setTransaction(SecretRedactor::redactString($transaction));
        }

        $event->setBreadcrumb(array_map(self::beforeBreadcrumb(...), $event->getBreadcrumbs()));

        $user = $event->getUser();
        $user?->setIpAddress(null);
        $user?->setEmail(null);

        return $event;
    }

    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();

        if ($message !== null) {
            $breadcrumb = $breadcrumb->withMessage(SecretRedactor::redactString($message));
        }

        foreach ($breadcrumb->getMetadata() as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata($name, SecretRedactor::redactEntry($name, $value));
        }

        return $breadcrumb;
    }

    /** Аргументи функцій у кадрах стека: токен, переданий параметром (клієнт Bot API), — теж секрет. */
    private static function scrubStacktrace(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars(SecretRedactor::redactValues($frame->getVars()));
        }
    }
}
