<?php

namespace App\Modules\Notifications\Contracts;

use App\Modules\Notifications\Data\StaffPushMessage;

/**
 * Push на пристрої майстра (арх. 9.3). Реалізація FCM (kreait/laravel-firebase, data-only, токени user_devices) —
 * задача 1.4.6; до того LogStaffPush лише пише в журнал вид і id сповіщення.
 */
interface StaffPush
{
    public function send(StaffPushMessage $message): void;
}
