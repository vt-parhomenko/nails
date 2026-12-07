<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Tenants\Actions\BumpCalendarVersion;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Що робить кожна зміна послуг наприкінці своєї транзакції (арх. 3.2, 6.5):
 * - calendar_version++ — у тій самій транзакції, бо послуги (тривалість, буфери, хто виконує) змінюють вікна;
 *   розмовні назви на вікна не впливають, для них версія не змінюється;
 * - подія ServicesChanged після коміту (purge сторінок, з AI-віхи — словник STT). Slug береться тут, у транзакції:
 *   після коміту контексту тенанта в БД уже немає.
 */
final readonly class ServiceSideEffects
{
    public function __construct(
        private BumpCalendarVersion $calendarVersion,
        private Dispatcher $events,
    ) {}

    /**
     * @param  list<string>  $serviceIds
     */
    public function changed(Connection $db, string $tenantId, array $serviceIds, bool $affectsAvailability = true): void
    {
        if ($affectsAvailability) {
            $this->calendarVersion->handle($db, $tenantId);
        }

        $slug = $db->table('tenants')->where('id', $tenantId)->value('slug');

        if (! is_string($slug)) {
            throw new LogicException('The tenant row is not visible in the current transaction.');
        }

        $this->events->dispatch(new ServicesChanged($tenantId, $slug, array_values(array_unique($serviceIds))));
    }
}
