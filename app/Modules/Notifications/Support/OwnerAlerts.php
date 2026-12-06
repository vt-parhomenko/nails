<?php

namespace App\Modules\Notifications\Support;

use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Mail\Message;
use Psr\Log\LoggerInterface;

/**
 * Алерти власнику системи (арх. 9.3): журнал (warning) і пошта на config notifications.owner_email, якщо її задано.
 * Службовий Telegram-бот додасть задача 1.7.3 (Z12). Без ПД: лише slug та id тенанта, відсотки й дати.
 */
final readonly class OwnerAlerts
{
    public function __construct(private LoggerInterface $log, private MailFactory $mail) {}

    public function send(string $subject, string $text): void
    {
        $this->log->warning('Owner alert: '.$subject);

        $email = config('notifications.owner_email');

        if (is_string($email) && $email !== '') {
            $this->mail->mailer()->raw($text, fn (Message $message) => $message->to($email)->subject($subject));
        }
    }
}
