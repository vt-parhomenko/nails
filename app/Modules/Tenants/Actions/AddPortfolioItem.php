<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Data\NewPortfolioItem;
use App\Modules\Tenants\Data\PortfolioItem;
use App\Modules\Tenants\Jobs\ProcessLandingImage;
use App\Modules\Tenants\Support\LandingMedia;
use App\Modules\Tenants\Support\LandingRows;
use App\Modules\Tenants\Support\PortfolioReferences;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Нове фото портфоліо (POST /portfolio, арх. 7.4, 11.7): до LIMIT фото на тенант [П] — ліміт рахується під блокуванням
 * рядка tenant_landing, тож паралельні завантаження його не перевищать. Фото стає останнім, у стані processing;
 * варіанти робить задача ProcessLandingImage у черзі media після коміту, а на лендінгу фото з'являється, коли готове.
 * action_log portfolio.create.
 */
final readonly class AddPortfolioItem
{
    /** Найбільше фото портфоліо на тенант (арх. 4.2, 17 п. 39). */
    public const int LIMIT = 30;

    public function __construct(
        private PortfolioReferences $references,
        private LandingMedia $media,
        private Dispatcher $bus,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, NewPortfolioItem $data, ActorKind $actor, ?string $actorId, ?string $userId = null): PortfolioItem
    {
        $this->references->assert($data->staffId, $data->serviceId);
        LandingRows::lock($db, $tenantId);

        if ($db->table('portfolio_items')->count() >= self::LIMIT) {
            throw ValidationException::withMessages(['photo' => __('tenants.portfolio.limit', ['limit' => self::LIMIT])]);
        }

        $id = (string) Str::uuid7();
        $imageId = LandingMedia::newImageId();
        $this->media->storeOriginal($imageId, $data->contents);

        try {
            $db->table('portfolio_items')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'staff_id' => $data->staffId,
                'service_id' => $data->serviceId,
                'image_id' => $imageId,
                'original_path' => $imageId,
                'caption' => $data->caption,
                'position' => $db->raw('(select coalesce(max(position) + 1, 0) from portfolio_items)'),
                'created_at' => $db->raw('now()'),
                'updated_at' => $db->raw('now()'),
            ]);
        } catch (Throwable $e) {
            $this->media->delete($imageId);

            throw $e;
        }

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'portfolio_item',
            entityId: $id,
            operation: 'portfolio.create',
            after: ['image_id' => $imageId, 'staff_id' => $data->staffId, 'service_id' => $data->serviceId, 'has_caption' => $data->caption !== null],
            versionAfter: 1,
            userId: $userId,
        );

        $this->bus->dispatch((new ProcessLandingImage($tenantId, $imageId, null))->afterCommit());

        $row = $db->table('portfolio_items')->where('id', $id)->first() ?? throw new LogicException('The new portfolio item is not visible.');

        return PortfolioItem::fromRow($row);
    }
}
