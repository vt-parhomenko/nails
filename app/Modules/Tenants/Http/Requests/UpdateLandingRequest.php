<?php

namespace App\Modules\Tenants\Http\Requests;

use App\Modules\Tenants\Data\LandingContent;
use App\Modules\Tenants\Enums\LandingBlock;
use App\Modules\Tenants\Enums\LandingContact;
use App\Modules\Tenants\Support\AccentColor;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PUT /api/v1/tenant/landing (арх. 7.4, 11.7): уся редагована частина чернетки одразу — заміна, а не злиття, тож
 * кожне поле обов'язкове (null — для текстів). Фото змінюють окремі запити. Порядок контактів і послуг — порядок у
 * переліках; чого в переліку немає, сторінка покаже в кінці.
 */
final class UpdateLandingRequest extends FormRequest
{
    /** Текст з абзацами: без керівних символів, крім переносу рядка й табуляції. */
    public const string MULTILINE_TEXT = '/^[^\x{0}-\x{8}\x{B}\x{C}\x{E}-\x{1F}\x{7F}]*$/u';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $blocks = array_map(static fn (LandingBlock $block): string => $block->value, LandingBlock::cases());

        return [
            /** Колір акценту: ключ пресету з `accent_presets` або власний `#rrggbb` (достатньо темний для білого тла). */
            'accent_color' => ['required', 'string', 'max:16'],
            /** Підзаголовок під ім'ям, один рядок до 80 символів; `null` — без нього. */
            'headline' => ['present', 'nullable', 'string', 'max:'.LandingContent::HEADLINE_MAX, 'regex:'.UpdateTenantProfileRequest::PLAIN_TEXT],
            /** Опис — простий текст до 1000 символів, з абзацами; `null` — без опису. */
            'about' => ['present', 'nullable', 'string', 'max:'.LandingContent::ABOUT_MAX, 'regex:'.self::MULTILINE_TEXT],
            /** Контакти в порядку показу: `kind` — `phone`, `address`, `instagram`, `telegram`, `viber`; значення — з профілю. */
            'contacts' => ['present', 'array', 'max:'.count(LandingContact::cases())],
            'contacts.*' => ['array:kind,visible'],
            'contacts.*.kind' => ['required', Rule::enum(LandingContact::class), 'distinct'],
            'contacts.*.visible' => ['required', 'boolean'],
            /** Послуги в порядку показу з прапорцем `visible`; лише послуги для онлайн-запису. */
            'services' => ['present', 'array', 'max:500'],
            'services.*' => ['array:service_id,visible'],
            'services.*.service_id' => ['required', 'uuid', 'distinct'],
            'services.*.visible' => ['required', 'boolean'],
            /** Видимість блоків `about`, `services`, `portfolio`, `contacts`; невказаний — видно. */
            'blocks' => ['present', 'array:'.implode(',', $blocks)],
            'blocks.*' => ['boolean'],
            /** Чи показувати сторінку в пошукових системах і в /sitemap.xml. */
            'indexable' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'accent_color' => (string) __('tenants.attributes.accent_color'),
            'headline' => (string) __('tenants.attributes.headline'),
            'about' => (string) __('tenants.attributes.about'),
            'contacts' => (string) __('tenants.attributes.landing_contacts'),
            'services' => (string) __('tenants.attributes.landing_services'),
            'blocks' => (string) __('tenants.attributes.blocks'),
            'indexable' => (string) __('tenants.attributes.indexable'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'headline.regex' => (string) __('tenants.plain_text'),
            'about.regex' => (string) __('tenants.landing.about_format'),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $accent = $this->input('accent_color');

                if ($validator->errors()->has('accent_color') || ! is_string($accent)) {
                    return;
                }

                $normalized = AccentColor::normalize($accent);

                if ($normalized === null) {
                    $validator->errors()->add('accent_color', (string) __('tenants.landing.accent_invalid'));
                } elseif (! AccentColor::readableOnSurface($normalized)) {
                    $validator->errors()->add('accent_color', (string) __('tenants.landing.accent_too_light'));
                }
            },
        ];
    }

    public function content(): LandingContent
    {
        $text = function (string $key): ?string {
            $value = $this->validated($key);

            return is_string($value) && trim($value) !== '' ? str_replace("\r\n", "\n", $value) : null;
        };
        $list = fn (string $key): array => is_array($this->validated($key)) ? array_values($this->validated($key)) : [];

        return LandingContent::fromArray([
            'accent_color' => AccentColor::normalize($this->string('accent_color')->toString()),
            'headline' => $text('headline'),
            'about' => $text('about'),
            'contacts' => array_map(static fn (array $c): array => ['kind' => $c['kind'], 'visible' => filter_var($c['visible'], FILTER_VALIDATE_BOOL)], $list('contacts')),
            'services' => array_map(static fn (array $s): array => ['service_id' => strtolower((string) $s['service_id']), 'visible' => filter_var($s['visible'], FILTER_VALIDATE_BOOL)], $list('services')),
            'blocks' => array_map(static fn (mixed $v): bool => filter_var($v, FILTER_VALIDATE_BOOL), is_array($this->validated('blocks')) ? $this->validated('blocks') : []),
            'indexable' => $this->boolean('indexable'),
        ]);
    }
}
