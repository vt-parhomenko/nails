<?php

namespace App\Modules\Booking\Contracts;

use App\Modules\Clients\Data\ChannelIdentityView;
use Carbon\CarbonImmutable;

/**
 * Записи, які бачить і може змінювати клієнт у каналі (арх. 4.5, 7.5, 8.6.2; задача 2.1.1): Mini App (/tg/bookings,
 * 2.4.1) і get_my_bookings клієнтського агента (2.5.2). Викликається в транзакції тенанта.
 *
 * Правило link_status: verified і by_staff — усі записи клієнта ідентичності (і створені нею самою); candidate і
 * unlinked — лише записи, створені цією ідентичністю (appointments.channel_identity_id): інакше будь-хто, назвавши
 * чужий номер, побачив би чужі записи. Чужий запис — як неіснуючий (404).
 */
interface IdentityBookings
{
    /**
     * id видимих записів у будь-якому статусі, від найближчого; з $from — лише ті, що закінчуються не раніше.
     *
     * @return list<string>
     */
    public function visibleTo(ChannelIdentityView $identity, ?CarbonImmutable $from = null): array;

    /** id запису за public_id, якщо ідентичність його бачить, інакше null. */
    public function visibleByPublicId(ChannelIdentityView $identity, string $publicId): ?string;
}
