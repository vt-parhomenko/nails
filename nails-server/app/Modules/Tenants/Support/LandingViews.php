<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Tenants\Contracts\LandingDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\AccentTokens;
use App\Modules\Tenants\Data\LandingContent;
use App\Modules\Tenants\Data\LandingPage;
use App\Modules\Tenants\Data\LandingState;
use App\Modules\Tenants\Data\PortfolioItem;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Enums\LandingContact;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use stdClass;

/**
 * Читання лендінгу й портфоліо поточного тенанта (арх. 7.4, 11.7) у транзакції тенанта (tenant.token, tenant.slug):
 * стан для API майстра, дані публічної сторінки /{slug} і акцент для сторінки запису (LandingDirectory).
 */
#[Scoped]
final readonly class LandingViews implements LandingDirectory
{
    public function __construct(
        private DatabaseManager $db,
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
    ) {}

    public function state(TenantProfile $tenant): LandingState
    {
        $row = LandingRows::find($this->connection(), $tenant->id);
        $draft = LandingRows::draft($row);
        $published = LandingRows::published($row);

        return new LandingState(
            slug: $tenant->slug,
            draft: $draft,
            services: $draft->serviceOrder($this->services->bookableByClients()),
            contacts: array_map(
                fn (array $entry): array => [...$entry, 'filled' => self::filled($tenant, $entry['kind'])],
                $draft->contactOrder(),
            ),
            publishedAt: $row !== null && is_string($row->published_at) ? CarbonImmutable::parse($row->published_at) : null,
            hasUnpublishedChanges: $published === null || $published->toArray() != $draft->toArray(),
            version: (int) ($row->version ?? 1),
            timezone: $tenant->timezone,
        );
    }

    /**
     * Усі фото портфоліо в порядку показу.
     *
     * @return list<PortfolioItem>
     */
    public function portfolio(): array
    {
        return array_values($this->connection()->table('portfolio_items')
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (stdClass $row): PortfolioItem => PortfolioItem::fromRow($row))
            ->all());
    }

    public function portfolioItem(string $id): ?PortfolioItem
    {
        $row = $this->connection()->table('portfolio_items')->where('id', $id)->first();

        return $row === null ? null : PortfolioItem::fromRow($row);
    }

    /**
     * Дані публічного лендінгу: опублікована версія або, до першої публікації, типовий вміст (без індексації).
     */
    public function page(string $tenantId): ?LandingPage
    {
        $tenant = $this->tenants->profile($tenantId);

        if ($tenant === null) {
            return null;
        }

        $published = LandingRows::published(LandingRows::find($this->connection(), $tenantId));
        $content = $published ?? new LandingContent;
        $services = array_values(array_map(
            static fn (array $entry) => $entry['service'],
            array_filter($content->serviceOrder($this->services->bookableByClients()), static fn (array $entry): bool => $entry['visible']),
        ));

        return new LandingPage(
            tenant: $tenant,
            content: $content,
            isPublished: $published !== null,
            services: $services,
            portfolio: array_values(array_filter($this->portfolio(), static fn (PortfolioItem $item): bool => $item->isReady())),
            accent: AccentColor::tokens($content->accentColor),
        );
    }

    public function accent(string $tenantId): AccentTokens
    {
        return AccentColor::tokens(LandingRows::published(LandingRows::find($this->connection(), $tenantId))?->accentColor);
    }

    /** Чи є в профілі значення контакту (Telegram — після підключення бота, етап 2). */
    public static function filled(TenantProfile $tenant, LandingContact $kind): bool
    {
        return match ($kind) {
            LandingContact::Phone => $tenant->contacts->phone !== null,
            LandingContact::Address => $tenant->city !== null || $tenant->address !== null,
            LandingContact::Instagram => $tenant->contacts->instagramUsername !== null,
            LandingContact::Telegram => false,
            LandingContact::Viber => $tenant->contacts->viberUrl !== null,
        };
    }

    private function connection(): Connection
    {
        return $this->db->connection(TenantDb::CONNECTION);
    }
}
