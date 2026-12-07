<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Data\StaffLogin;
use App\Platform\Support\PhoneNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Вхід за телефоном і одноразовим кодом. Телефон — український мобільний у будь-якому звичному записі
 * (`+380 67 123 45 67`, `0671234567`).
 */
final class IssueTokenRequest extends FormRequest
{
    /*
     * Телефон нормалізується в E.164 тим самим правилом, що й у консолі оператора (PhoneNumber). Формат коду
     * тут не перевіряється: неправильний код має рахуватися як спроба (LoginCodes), а не відсікатися валідацією.
     */

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Телефон майстра, наприклад `+380671234567`. */
            'phone' => ['required', 'string', 'max:32'],
            /** Одноразовий код із 6 цифр (SMS або `auth:login-code`). */
            'code' => ['required', 'string', 'max:16'],
            /** Стабільний ідентифікатор встановлення застосунку: повторний вхід з нього замінює попередній токен. */
            'device_id' => ['required', 'string', 'max:100'],
            /** Назва пристрою для списку сесій, наприклад `Google Pixel 8`. */
            'device_name' => ['required', 'string', 'max:100'],
            /** Кабінет, якщо користувач має кілька членств; без нього — найстаріше активне. */
            'tenant_id' => ['nullable', 'uuid'],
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
            },
        ];
    }

    public function login(): StaffLogin
    {
        $tenantId = $this->validated('tenant_id');

        return new StaffLogin(
            phoneE164: (string) PhoneNumber::normalizeUaMobile($this->string('phone')->toString()),
            code: $this->string('code')->toString(),
            deviceId: $this->string('device_id')->toString(),
            deviceName: $this->string('device_name')->toString(),
            tenantId: is_string($tenantId) ? strtolower($tenantId) : null,
        );
    }
}
