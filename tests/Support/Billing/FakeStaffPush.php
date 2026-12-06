<?php

namespace Tests\Support\Billing;

use App\Modules\Notifications\Contracts\StaffPush;
use App\Modules\Notifications\Data\StaffPushMessage;

/**
 * Push майстру в тестах: запам'ятовує повідомлення замість FCM (1.4.6) чи журналу.
 */
final class FakeStaffPush implements StaffPush
{
    /** @var list<StaffPushMessage> */
    public array $sent = [];

    public function send(StaffPushMessage $message): void
    {
        $this->sent[] = $message;
    }
}
