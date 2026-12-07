<?php

namespace App\Modules\Tenants\Http\Resources;

use App\Modules\Tenants\Data\LandingImage;
use App\Modules\Tenants\Data\LandingState;
use App\Modules\Tenants\Enums\AccentPreset;
use App\Modules\Tenants\Enums\LandingBlock;
use App\Modules\Tenants\Support\TenantLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Чернетка лендінгу й стан публікації: GET/PUT /api/v1/tenant/landing і відповіді на зміну фото й публікацію
 * (арх. 7.4, 11.7). Ті самі ключі, що й у тілі PUT, плюс фото, перелік пресетів і стан публікації.
 *
 * @property-read LandingState $resource
 */
final class LandingResource extends JsonResource
{
    public function __construct(private readonly LandingState $state)
    {
        parent::__construct($state);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $draft = $this->state->draft;

        return [
            /** Адреса лендінгу `example.ua/{slug}`. */
            'url' => TenantLinks::landing($this->state->slug),
            /** Колір акценту: ключ пресету або `#rrggbb`. */
            'accent_color' => $draft->accentColor,
            /** 8 пресетів кольору акценту: ключ і колір. */
            'accent_presets' => collect(AccentPreset::cases())->map(fn (AccentPreset $preset): array => [
                'key' => $preset->value,
                'color' => $preset->color(),
            ])->values()->all(),
            'headline' => $draft->headline,
            'about' => $draft->about,
            /** Обкладинка; `null` — немає. */
            'hero' => self::image($draft->hero),
            /** Аватар; `null` — немає. */
            'avatar' => self::image($draft->avatar),
            /** Усі види контактів у порядку показу; `filled` — чи є значення в профілі (без нього контакт не видно). */
            'contacts' => collect($this->state->contacts)->map(fn (array $c): array => [
                'kind' => $c['kind'],
                'visible' => $c['visible'],
                'filled' => $c['filled'],
            ])->values()->all(),
            /** Послуги для онлайн-запису в порядку показу. */
            'services' => collect($this->state->services)->map(fn (array $s): array => [
                'service_id' => $s['service']->id,
                'name' => $s['service']->name,
                'visible' => $s['visible'],
            ])->values()->all(),
            /**
             * Видимість блоків: ключ блоку → чи показувати.
             *
             * @var array<string, bool>
             */
            'blocks' => collect(LandingBlock::cases())->mapWithKeys(fn (LandingBlock $block): array => [$block->value => $draft->shows($block)])->all(),
            'indexable' => $draft->indexable,
            /** Коли лендінг публікували востаннє; `null` — ще ні (сторінка показує типовий вигляд і не індексується). */
            'published_at' => $this->state->publishedAt?->setTimezone($this->state->timezone)->toIso8601String(),
            /** Чи відрізняється чернетка від опублікованої версії. */
            'has_unpublished_changes' => $this->state->hasUnpublishedChanges,
            /** Версія чернетки. */
            'version' => $this->state->version,
        ];
    }

    /**
     * @return array{status: string, width: int|null, height: int|null, url: string|null, thumbnail_url: string|null}|null
     */
    private static function image(?LandingImage $image): ?array
    {
        return $image === null ? null : LandingImageResource::toArray($image->imageId, $image->status->value, $image->width, $image->height, $image->widths);
    }
}
