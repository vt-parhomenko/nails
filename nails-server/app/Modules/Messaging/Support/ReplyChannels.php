<?php

namespace App\Modules\Messaging\Support;

use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Messaging\Data\ReplyChannel;
use App\Modules\Messaging\Enums\ChannelAccountStatus;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\MessagePurpose;

/**
 * Чи може майстер відповісти в розмові (арх. 9.2; задача 2.1.3): відповідь іде лише каналом розмови (без фолбеку) —
 * драйвер є, бот підключено й токен дійсний (вебхук чужий — відправці не заважає), ідентичність досяжна для відповіді
 * (ChannelDriver::eligibility з призначенням reply: Start натиснуто, бота не заблоковано). SMS — лише явним вибором
 * майстра: SMS-розмови й драйвера TurboSMS ще немає (задачі 2.1.2, 2.2.1), тож поки not_connected.
 */
final readonly class ReplyChannels
{
    /** Ідентичність, стерта на прохання клієнтки (client:erase): писати нікому. */
    public const string REASON_ERASED = 'client_erased';

    public function __construct(private ChannelDrivers $drivers) {}

    /**
     * Канал розмови й SMS — варіанти для вибору в застосунку.
     *
     * @return list<ReplyChannel>
     */
    public function options(ChannelKind $channel, ?ChannelAccountStatus $account, ?ChannelIdentityView $identity): array
    {
        $options = [$this->check($channel, $channel, $account, $identity)];

        if ($channel !== ChannelKind::Sms) {
            $options[] = $this->check(ChannelKind::Sms, $channel, $account, $identity);
        }

        return $options;
    }

    public function check(ChannelKind $chosen, ChannelKind $conversation, ?ChannelAccountStatus $account, ?ChannelIdentityView $identity): ReplyChannel
    {
        // SMS з розмови іншого каналу — окрема SMS-розмова клієнтки й TurboSMS (2.1.2, 2.2.1).
        if ($chosen !== $conversation || $chosen === ChannelKind::Sms) {
            return new ReplyChannel($chosen, false, ReplyChannel::REASON_NOT_CONNECTED);
        }

        $driver = $this->drivers->for($chosen);

        if ($driver === null) {
            return new ReplyChannel($chosen, false, ReplyChannel::REASON_NOT_CONNECTED);
        }

        if ($chosen->hasAccounts() && ! in_array($account, [ChannelAccountStatus::Active, ChannelAccountStatus::WebhookMismatch], true)) {
            return new ReplyChannel($chosen, false, ReplyChannel::REASON_ACCOUNT_UNAVAILABLE);
        }

        if ($identity === null || $identity->isErased()) {
            return new ReplyChannel($chosen, false, self::REASON_ERASED);
        }

        $eligibility = $driver->eligibility($identity, MessagePurpose::Reply);

        return new ReplyChannel($chosen, $eligibility->eligible, $eligibility->eligible ? null : $eligibility->reason);
    }
}
