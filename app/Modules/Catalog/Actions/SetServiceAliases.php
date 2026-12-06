<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Exceptions\ServiceNotFound;
use App\Modules\Catalog\Support\AliasNormalizer;
use App\Modules\Catalog\Support\ServiceRows;
use App\Modules\Catalog\Support\ServiceSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Розмовні назви послуги для агента і словника STT (PUT /services/{id}/aliases, арх. 4.3, 8.3): замінює список
 * цілком. Назви нормалізуються (AliasNormalizer), повтори зливаються; нові — з джерелом manual, наявні зберігають
 * своє (зокрема staff_choice, яке з AI-віхи запам'ятовує агент).
 *
 * Той самий набір — нічого не пишеться. Інакше version++ послуги, action_log (service.aliases) і ServicesChanged
 * після коміту. calendar_version не змінюється: назви не впливають на вікна.
 */
final readonly class SetServiceAliases
{
    public function __construct(private ServiceSideEffects $effects) {}

    /**
     * @param  list<string>  $aliases  як ввів майстер
     *
     * @throws ServiceNotFound
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, string $serviceId, array $aliases, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $row = ServiceRows::lock($db, $tenantId, $serviceId);
        $after = AliasNormalizer::validated($aliases);
        $before = ServiceRows::aliases($db, $tenantId, $serviceId);

        if ($before === $after) {
            return;
        }

        ServiceRows::replaceAliases($db, $tenantId, $serviceId, $after);
        $db->table('services')->where('tenant_id', $tenantId)->where('id', $serviceId)
            ->update(['version' => $db->raw('version + 1'), 'updated_at' => $db->raw('now()')]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'service',
            entityId: $serviceId,
            operation: 'service.aliases',
            before: ['aliases' => $before],
            after: ['aliases' => $after],
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, [$serviceId], affectsAvailability: false);
    }
}
