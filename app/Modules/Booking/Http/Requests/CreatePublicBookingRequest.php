<?php

namespace App\Modules\Booking\Http\Requests;

use App\Modules\Booking\Data\PublicBooking;
use App\Modules\Booking\Enums\ReferralSource;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Platform\Security\Turnstile\TurnstileVerifier;
use App\Platform\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * POST /api/public/v1/{slug}/bookings (арх. 7.5, 11.4). Телефон — український мобільний у будь-якому звичному
 * записі (джерело істини — сервер, `phone:UA,mobile`), зберігається в E.164.
 */
final class CreatePublicBookingRequest extends FormRequest
{
    /** Ім'я з форми (арх. 11.4): 2–40 символів, літери, пробіл, дефіс, апостроф; першою — літера. */
    public const string NAME_PATTERN = "/^(?=.{2,40}$)\\p{L}[\\p{L}\\p{M} '’ʼ-]*$/u";

    /** Момент початку: ISO 8601 зі зсувом (`+02:00`, `+0200` або `Z`), із секундами або без. */
    public const string START_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:?\d{2})$/D';

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            // Зайві пробіли з форми не мають валити валідацію й потрапляти в запис.
            $this->merge(['name' => preg_replace('/\s+/u', ' ', trim($name)) ?? $name]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Основна послуга чи комбо (`id` з bootstrap сторінки запису). */
            'service_id' => ['required', 'uuid'],
            /** Додаткові послуги до основної, до 10, без повторів. */
            'addon_ids' => ['nullable', 'array', 'max:'.AvailabilityQuery::MAX_ADDONS],
            'addon_ids.*' => ['uuid', 'distinct'],
            /**
             * Майстер. Можна не вказувати (`null`): у соло — єдиний майстер, що приймає онлайн-запис; у студії з
             * «будь-який вільний» — майстра призначить сервер (найщільніший графік, далі менше навантаження).
             */
            'staff_id' => ['nullable', 'uuid'],
            /** Початок обраного вікна — `start` з `GET /availability/slots`, ISO 8601 з будь-яким зсувом. */
            'start' => ['required', 'string', 'regex:'.self::START_PATTERN],
            /** Ім'я клієнта: 2–40 символів, літери, пробіл, дефіс, апостроф. */
            'name' => ['required', 'string', 'regex:'.self::NAME_PATTERN],
            /** Телефон, наприклад `+380671234567` або `067 123 45 67`. */
            'phone' => ['required', 'string', 'max:32'],
            /** Згода на обробку ПД: чекбокс без попередньої позначки. */
            'consent' => ['required', 'array'],
            /** Версія тексту згоди, з яким погодився клієнт (`version` з `GET /consent` або bootstrap). */
            'consent.document_version' => ['required', 'string', 'max:32'],
            /** Мітка джерела посилання (`link`, `qr`, `ig`, `tg`); невідома ігнорується. */
            'src' => ['nullable', 'string', 'max:16'],
            /** Токен віджета Cloudflare Turnstile (`action: booking`). */
            'turnstile_token' => ['required', 'string', 'max:'.TurnstileVerifier::MAX_TOKEN_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => (string) __('booking.name_format'),
            'start.regex' => (string) __('validation.custom.start.iso8601'),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $phone = $this->input('phone');

                if (! $validator->errors()->has('phone') && (! is_string($phone) || PhoneNumber::normalizeUaMobile($phone) === null)) {
                    $validator->errors()->add('phone', __('validation.custom.phone.ua_mobile'));
                }

                $start = $this->input('start');

                if (! $validator->errors()->has('start') && (! is_string($start) || self::parseStart($start) === null)) {
                    $validator->errors()->add('start', __('validation.custom.start.iso8601'));
                }
            },
        ];
    }

    public function booking(): PublicBooking
    {
        $staffId = $this->validated('staff_id');
        $src = $this->validated('src');
        $addonIds = $this->validated('addon_ids') ?? [];

        return new PublicBooking(
            serviceId: strtolower($this->string('service_id')->toString()),
            addonIds: array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), is_array($addonIds) ? $addonIds : [])),
            staffId: is_string($staffId) ? strtolower($staffId) : null,
            start: $this->start(),
            name: $this->string('name')->toString(),
            phoneE164: (string) PhoneNumber::normalizeUaMobile($this->string('phone')->toString()),
            consentVersion: $this->string('consent.document_version')->toString(),
            referral: is_string($src) ? ReferralSource::tryFrom(strtolower($src)) : null,
            clientIp: $this->ip(),
            userAgent: $this->userAgent(),
        );
    }

    public function turnstileToken(): string
    {
        return $this->string('turnstile_token')->toString();
    }

    private function start(): CarbonImmutable
    {
        return self::parseStart($this->string('start')->toString())
            ?? throw new LogicException('The start was validated but cannot be parsed.');
    }

    /**
     * Момент у UTC або null, якщо дата чи час неіснуючі (31.02, 25:00) чи формат не той.
     */
    private static function parseStart(string $value): ?CarbonImmutable
    {
        if (preg_match(self::START_PATTERN, $value) !== 1) {
            return null;
        }

        // Шаблон гарантує щонайменше «YYYY-MM-DDTHH:MM» і зсув: двокрапка на позиції 16 — є секунди.
        $format = $value[16] === ':' ? '!Y-m-d\TH:i:sP' : '!Y-m-d\TH:iP';
        $parsed = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return CarbonImmutable::instance($parsed)->setTimezone('UTC');
    }
}
