<?php

namespace App\Modules\Scheduling\Enums;

/**
 * Частина вибору клієнта чи майстра, яка не підходить для запису (InvalidSelection). HTTP-шар перетворює її на
 * поле помилки 422 зі своєю назвою: service/addons/staff у вікнах, service_id/addon_ids/staff_id у записі.
 */
enum SelectionField: string
{
    case Service = 'service';

    case Addons = 'addons';

    case Staff = 'staff';
}
