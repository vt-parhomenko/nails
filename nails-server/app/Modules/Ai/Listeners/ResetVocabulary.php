<?php

namespace App\Modules\Ai\Listeners;

use App\Modules\Ai\Support\VocabularyBuilder;
use App\Modules\Booking\Events\AppointmentChanged;
use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Clients\Events\ClientsChanged;

/**
 * Скидає словник розпізнавання мовлення тенанта (арх. 8.3, задача 1.5.3) після коміту зміни, що його зачіпає: клієнти
 * (імена, розмовні назви, склейка, стирання), послуги (назви, розмовні назви) і записи (клієнт із записом потрапляє в
 * словник, а для майстра студії — ще й стає видимим). Синхронно: лише нова версія ключа в кеші.
 */
final readonly class ResetVocabulary
{
    public function __construct(private VocabularyBuilder $vocabulary) {}

    public function handle(ClientsChanged|ServicesChanged|AppointmentChanged $event): void
    {
        $this->vocabulary->forget($event->tenantId);
    }
}
