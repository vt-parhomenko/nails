<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Tenants\Enums\AccentPreset;
use App\Modules\Tenants\Enums\LandingBlock;
use App\Modules\Tenants\Enums\LandingContact;
use App\Modules\Tenants\Enums\LandingPhoto;
use App\Modules\Tenants\Support\AccentColor;

/**
 * Блоки лендінгу — чернетка чи опублікована версія tenant_landing (арх. 4.2, 11.7): колір акценту (пресет чи #rrggbb),
 * підзаголовок, опис (простий текст ≤ 1000), обкладинка й аватар, показ і порядок контактів (значення — з профілю
 * тенанта) і послуг (самі послуги — з каталогу), видимість блоків, дозвіл індексації.
 *
 * Порядок контактів і послуг зберігається як є; чого в ньому немає (новий вид контакту, нова послуга) — показується
 * в кінці, як за замовчуванням. Видалених послуг сторінка не показує.
 */
final readonly class LandingContent
{
    public const int ABOUT_MAX = 1000;

    public const int HEADLINE_MAX = 80;

    /**
     * @param  list<array{kind: LandingContact, visible: bool}>  $contacts
     * @param  list<array{service_id: string, visible: bool}>  $services
     * @param  array<string, bool>  $blocks  LandingBlock → видимість; чого немає — видно
     */
    public function __construct(
        public string $accentColor = AccentPreset::DEFAULT->value,
        public ?string $headline = null,
        public ?string $about = null,
        public ?LandingImage $hero = null,
        public ?LandingImage $avatar = null,
        public array $contacts = [],
        public array $services = [],
        public array $blocks = [],
        public bool $indexable = true,
    ) {}

    /**
     * З JSON tenant_landing; невідомі й пошкоджені значення замінюються типовими.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $accent = is_string($data['accent_color'] ?? null) ? AccentColor::normalize($data['accent_color']) : null;
        $contacts = [];
        $services = [];
        $blocks = [];

        foreach (is_array($data['contacts'] ?? null) ? $data['contacts'] : [] as $entry) {
            $kind = is_array($entry) && is_string($entry['kind'] ?? null) ? LandingContact::tryFrom($entry['kind']) : null;

            if ($kind !== null && ! in_array($kind, array_column($contacts, 'kind'), true)) {
                $contacts[] = ['kind' => $kind, 'visible' => ($entry['visible'] ?? true) !== false];
            }
        }

        foreach (is_array($data['services'] ?? null) ? $data['services'] : [] as $entry) {
            $id = is_array($entry) && is_string($entry['service_id'] ?? null) ? $entry['service_id'] : null;

            if ($id !== null && ! in_array($id, array_column($services, 'service_id'), true)) {
                $services[] = ['service_id' => $id, 'visible' => ($entry['visible'] ?? true) !== false];
            }
        }

        foreach (is_array($data['blocks'] ?? null) ? $data['blocks'] : [] as $block => $visible) {
            if (is_string($block) && LandingBlock::tryFrom($block) !== null && is_bool($visible)) {
                $blocks[$block] = $visible;
            }
        }

        return new self(
            accentColor: $accent ?? AccentPreset::DEFAULT->value,
            headline: self::text($data['headline'] ?? null),
            about: self::text($data['about'] ?? null),
            hero: LandingImage::fromArray($data['hero'] ?? null),
            avatar: LandingImage::fromArray($data['avatar'] ?? null),
            contacts: $contacts,
            services: $services,
            blocks: $blocks,
            indexable: ($data['indexable'] ?? true) !== false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'accent_color' => $this->accentColor,
            'headline' => $this->headline,
            'about' => $this->about,
            'hero' => $this->hero?->toArray(),
            'avatar' => $this->avatar?->toArray(),
            'contacts' => array_map(static fn (array $c): array => ['kind' => $c['kind']->value, 'visible' => $c['visible']], $this->contacts),
            'services' => $this->services,
            'blocks' => (object) $this->blocks,
            'indexable' => $this->indexable,
        ];
    }

    public function photo(LandingPhoto $photo): ?LandingImage
    {
        return $photo === LandingPhoto::Hero ? $this->hero : $this->avatar;
    }

    public function withPhoto(LandingPhoto $photo, ?LandingImage $image): self
    {
        return new self(
            accentColor: $this->accentColor,
            headline: $this->headline,
            about: $this->about,
            hero: $photo === LandingPhoto::Hero ? $image : $this->hero,
            avatar: $photo === LandingPhoto::Avatar ? $image : $this->avatar,
            contacts: $this->contacts,
            services: $this->services,
            blocks: $this->blocks,
            indexable: $this->indexable,
        );
    }

    /**
     * Ті самі фото з новими редагованими полями (PUT /tenant/landing фото не змінює).
     */
    public function withEditable(self $edited): self
    {
        return new self(
            accentColor: $edited->accentColor,
            headline: $edited->headline,
            about: $edited->about,
            hero: $this->hero,
            avatar: $this->avatar,
            contacts: $edited->contacts,
            services: $edited->services,
            blocks: $edited->blocks,
            indexable: $edited->indexable,
        );
    }

    /**
     * Усі види контактів у порядку показу: збережені, далі решта (видимі).
     *
     * @return list<array{kind: LandingContact, visible: bool}>
     */
    public function contactOrder(): array
    {
        $order = $this->contacts;

        foreach (LandingContact::cases() as $kind) {
            if (! in_array($kind, array_column($order, 'kind'), true)) {
                $order[] = ['kind' => $kind, 'visible' => true];
            }
        }

        return $order;
    }

    /**
     * Послуги каталогу в порядку лендінгу: збережені (лише ті, що є в $catalog), далі нові в порядку каталогу (видимі).
     *
     * @param  list<ServiceDetails>  $catalog
     * @return list<array{service: ServiceDetails, visible: bool}>
     */
    public function serviceOrder(array $catalog): array
    {
        $byId = [];

        foreach ($catalog as $service) {
            $byId[$service->id] = $service;
        }

        $order = [];

        foreach ($this->services as $entry) {
            if (isset($byId[$entry['service_id']])) {
                $order[] = ['service' => $byId[$entry['service_id']], 'visible' => $entry['visible']];
                unset($byId[$entry['service_id']]);
            }
        }

        foreach ($byId as $service) {
            $order[] = ['service' => $service, 'visible' => true];
        }

        return $order;
    }

    public function shows(LandingBlock $block): bool
    {
        return $this->blocks[$block->value] ?? true;
    }

    /**
     * Токени фото, на які посилається цей вміст.
     *
     * @return list<string>
     */
    public function imageIds(): array
    {
        return array_values(array_filter([$this->hero?->imageId, $this->avatar?->imageId]));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
