<?php

namespace App\Platform\Security;

use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/**
 * Tap каналу журналу (config/logging.php): додає SecretRedactor до логера каналу.
 *
 * Процесор додається останнім, тож виконується першим — ще до PsrLogMessageProcessor; це безпечно, бо
 * значення контексту, які той підставить у повідомлення, уже замасковані.
 */
final class RedactSecretsInLogs
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(new SecretRedactor);
        }
    }
}
