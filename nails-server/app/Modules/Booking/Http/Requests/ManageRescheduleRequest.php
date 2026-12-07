<?php

namespace App\Modules\Booking\Http\Requests;

use App\Platform\Support\IsoMoment;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /api/public/v1/b/{code}/reschedule (арх. 7.5, 11.5; задача 1.3.3): клієнт змінює лише час.
 */
final class ManageRescheduleRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Початок обраного вікна — `start` з `GET /b/{code}/slots`, ISO 8601 з будь-яким зсувом. */
            'start' => ['required', 'string', 'regex:'.IsoMoment::PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['start.regex' => (string) __('validation.custom.start.iso8601')];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $start = $this->input('start');

                if (! $validator->errors()->has('start') && (! is_string($start) || IsoMoment::parse($start) === null)) {
                    $validator->errors()->add('start', __('validation.custom.start.iso8601'));
                }
            },
        ];
    }

    public function start(): CarbonImmutable
    {
        return CreateAppointmentRequest::start($this->string('start')->toString());
    }
}
