<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Tenants\Data\LandingContent;
use App\Modules\Tenants\Support\LandingRows;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Зміна чернетки лендінгу (PUT /tenant/landing, арх. 7.4, 11.7): колір акценту, підзаголовок, опис, контакти й
 * послуги (показ і порядок), видимість блоків, індексація. Фото (обкладинка, аватар) лишаються як були: їх змінюють
 * окремі запити. Публічної сторінки чернетка не змінює — лише публікація (PublishLanding).
 *
 * Під блокуванням рядка tenant_landing; послуги — лише ті, на які клієнт може записатися (каталог тенанта), інакше 422.
 * Нічого не змінилося — нічого не пишеться; інакше version++ і action_log (landing.update зі зміненими полями).
 */
final readonly class UpdateLandingDraft
{
    public function __construct(private ServiceDirectory $services) {}

    /**
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, LandingContent $edited, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $this->assertServices($edited);

        $row = LandingRows::lock($db, $tenantId);
        $current = LandingRows::draft($row);
        $next = $current->withEditable($edited);
        $before = $current->toArray();
        $after = $next->toArray();
        $changed = array_keys(array_filter($after, static fn (mixed $value, string $key): bool => $value != $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        $db->table('tenant_landing')->where('tenant_id', $tenantId)->update([
            'draft' => LandingRows::encode($next),
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'landing',
            entityId: $tenantId,
            operation: 'landing.update',
            before: array_intersect_key($before, array_flip($changed)),
            after: array_intersect_key($after, array_flip($changed)),
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );
    }

    /**
     * @throws ValidationException
     */
    private function assertServices(LandingContent $edited): void
    {
        $known = array_map(static fn (ServiceDetails $service): string => $service->id, $this->services->bookableByClients());
        $errors = [];

        foreach ($edited->services as $index => $entry) {
            if (! in_array($entry['service_id'], $known, true)) {
                $errors["services.{$index}.service_id"] = (string) __('tenants.landing.service_unknown');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
