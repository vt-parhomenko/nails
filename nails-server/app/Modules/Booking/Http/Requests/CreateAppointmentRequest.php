<?php

namespace App\Modules\Booking\Http\Requests;

use App\Modules\Booking\Data\StaffBooking;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Platform\Support\IsoMoment;
use App\Platform\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * POST /api/v1/appointments (арх. 7.4; задача 1.2.5): запис майстром. Клієнт — `client_id` наявного або `client`
 * з іменем і (необов'язково) українським мобільним телефоном; одне з двох.
 */
final class CreateAppointmentRequest extends FormRequest
{
    /** Ім'я клієнта, як його записує майстер: 1–100 символів в один рядок, без керівних символів. */
    public const string CLIENT_NAME_PATTERN = '/^[^\p{C}]{1,100}$/u';

    public const int STAFF_NOTE_MAX = 1000;

    protected function prepareForValidation(): void
    {
        $name = $this->input('client.name');

        if (is_string($name)) {
            $client = (array) $this->input('client');
            $client['name'] = preg_replace('/\s+/u', ' ', trim($name)) ?? $name;
            $this->merge(['client' => $client]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Наявний клієнт тенанта. Або він, або `client`. */
            'client_id' => ['nullable', 'uuid'],
            /** Новий клієнт: ім'я і, якщо відомо, телефон (за телефоном сервер знайде наявного клієнта). */
            'client' => ['nullable', 'array:name,phone'],
            /** Ім'я, як його записує майстер, до 100 символів. */
            'client.name' => ['required_with:client', 'string', 'regex:'.self::CLIENT_NAME_PATTERN],
            /** Український мобільний, наприклад `+380671234567` або `067 123 45 67`. */
            'client.phone' => ['nullable', 'string', 'max:32'],
            /** Основна послуга чи комбо. */
            'service_id' => ['required', 'uuid'],
            /** Додаткові послуги до неї, до 10, без повторів. */
            'addon_ids' => ['nullable', 'array', 'max:'.AvailabilityQuery::MAX_ADDONS],
            'addon_ids.*' => ['uuid', 'distinct'],
            /** Майстер. Без нього — сам учасник; майстер студії записує лише до себе. */
            'staff_id' => ['nullable', 'uuid'],
            /** Початок, ISO 8601 з будь-яким зсувом; будь-який час (сітка вікон для майстра не обов'язкова). */
            'start' => ['required', 'string', 'regex:'.IsoMoment::PATTERN],
            /** Підтвердження запису поза графіком: без нього такий запис дає 422 `outside_hours_confirmation_required`. */
            'outside_hours' => ['nullable', 'boolean'],
            /** «Повідомити клієнта». Зберігається в історії запису; повідомлення піде, коли з'являться канали (етап 2). */
            'notify_client' => ['nullable', 'boolean'],
            /** Нотатка майстра до запису. */
            'staff_note' => ['nullable', 'string', 'max:'.self::STAFF_NOTE_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'client.name.regex' => (string) __('appointments.client_name_format'),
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
                $hasId = $this->filled('client_id');
                $hasNew = $this->filled('client');

                if (! $validator->errors()->has('client_id') && $hasId === $hasNew) {
                    $validator->errors()->add('client_id', __($hasId ? 'appointments.client_ambiguous' : 'appointments.client_required'));
                }

                $phone = $this->input('client.phone');

                if (! $validator->errors()->has('client.phone') && $phone !== null && (! is_string($phone) || PhoneNumber::normalizeUaMobile($phone) === null)) {
                    $validator->errors()->add('client.phone', __('validation.custom.phone.ua_mobile'));
                }

                $start = $this->input('start');

                if (! $validator->errors()->has('start') && (! is_string($start) || IsoMoment::parse($start) === null)) {
                    $validator->errors()->add('start', __('validation.custom.start.iso8601'));
                }
            },
        ];
    }

    public function staffId(): ?string
    {
        $staff = $this->validated('staff_id');

        return is_string($staff) ? strtolower($staff) : null;
    }

    public function booking(string $staffId): StaffBooking
    {
        $clientId = $this->validated('client_id');
        $name = $this->validated('client.name');
        $phone = $this->validated('client.phone');
        $addonIds = $this->validated('addon_ids') ?? [];
        $note = $this->validated('staff_note');

        return new StaffBooking(
            staffId: $staffId,
            serviceId: strtolower($this->string('service_id')->toString()),
            addonIds: array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), is_array($addonIds) ? $addonIds : [])),
            start: self::start($this->string('start')->toString()),
            clientId: is_string($clientId) ? strtolower($clientId) : null,
            clientName: is_string($name) ? $name : null,
            clientPhoneE164: is_string($phone) ? PhoneNumber::normalizeUaMobile($phone) : null,
            outsideHoursConfirmed: $this->boolean('outside_hours'),
            notifyClient: $this->boolean('notify_client'),
            staffNote: is_string($note) && trim($note) !== '' ? trim($note) : null,
        );
    }

    public static function start(string $value): CarbonImmutable
    {
        return IsoMoment::parse($value) ?? throw new LogicException('The start was validated but cannot be parsed.');
    }
}
