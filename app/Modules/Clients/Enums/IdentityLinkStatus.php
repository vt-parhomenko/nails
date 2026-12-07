<?php

namespace App\Modules\Clients\Enums;

/**
 * Як ідентичність каналу прив'язана до клієнта (channel_identities.link_status, арх. 4.5):
 * - verified — за підтвердженим телефоном (свій контакт у Telegram), склейка автоматична;
 * - by_staff — прив'язав майстер (POST /channel-identities/{id}/link);
 * - candidate — телефон не підтверджено (введено в чаті чи на веб-сторінці): записи прив'язуються до клієнта з цим
 *   номером, але в цьому каналі видно лише записи, створені самою ідентичністю (інакше будь-хто, назвавши чужий номер,
 *   побачив би чужі записи); майстер бачить «Можливо, це …» і «Об'єднати»;
 * - unlinked — клієнта немає (або майстер роз'єднав).
 *
 * Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum IdentityLinkStatus: string
{
    case Verified = 'verified';
    case ByStaff = 'by_staff';
    case Candidate = 'candidate';
    case Unlinked = 'unlinked';

    /** Ідентичність — справді цей клієнт: у каналі видно всі його записи й дані (арх. 7.5, 8.6.2). */
    public function trusted(): bool
    {
        return $this === self::Verified || $this === self::ByStaff;
    }
}
