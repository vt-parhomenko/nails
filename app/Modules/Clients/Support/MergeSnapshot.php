<?php

namespace App\Modules\Clients\Support;

use JsonSerializable;
use stdClass;

/**
 * Знімок склейки (client_merges.snapshot, арх. 4.5): поля into, які склейка може змінити, — до й після, і id усього,
 * що перейшло від from до into. Роз'єднання повертає поле, лише якщо воно досі таке, як після склейки (інакше його
 * змінили пізніше — лишаємо), і повертає лише ті рядки, що досі належать into.
 */
final readonly class MergeSnapshot implements JsonSerializable
{
    /** Поля into, які склейка може змінити (з урахуванням CHECK clients_blocked_consistency — блокування цілком). */
    public const array FIELDS = [
        'phone_e164', 'phone_source', 'phone_verified_at', 'notes', 'preferred_staff_id', 'blocked_at', 'blocked_reason', 'blocked_by',
    ];

    /**
     * @param  array<string, string|null>  $intoBefore
     * @param  array<string, string|null>  $intoAfter
     * @param  list<string>  $appointmentIds
     * @param  list<string>  $consentIds
     * @param  list<string>  $identityIds
     * @param  list<string>  $aliasIds
     */
    public function __construct(
        public array $intoBefore,
        public array $intoAfter,
        public array $appointmentIds,
        public array $consentIds,
        public array $identityIds,
        public array $aliasIds,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public static function intoFields(stdClass $row): array
    {
        $fields = [];

        foreach (self::FIELDS as $field) {
            $value = $row->{$field} ?? null;
            $fields[$field] = $value === null ? null : (string) $value;
        }

        return $fields;
    }

    /**
     * Поля into після склейки з from: порожнє береться з from, нотатки дописуються, блокування from переходить.
     *
     * @param  array<string, string|null>  $into
     * @param  array<string, string|null>  $from
     * @return array<string, string|null>
     */
    public static function merged(array $into, array $from): array
    {
        $merged = $into;

        if ($into['phone_e164'] === null && $from['phone_e164'] !== null) {
            $merged['phone_e164'] = $from['phone_e164'];
            $merged['phone_source'] = $from['phone_source'];
            $merged['phone_verified_at'] = $from['phone_verified_at'];
        }

        if ($from['notes'] !== null && $from['notes'] !== '') {
            $merged['notes'] = $into['notes'] === null || $into['notes'] === '' ? $from['notes'] : $into['notes']."\n\n".$from['notes'];
        }

        $merged['preferred_staff_id'] = $into['preferred_staff_id'] ?? $from['preferred_staff_id'];

        if ($into['blocked_at'] === null && $from['blocked_at'] !== null) {
            $merged['blocked_at'] = $from['blocked_at'];
            $merged['blocked_reason'] = $from['blocked_reason'];
            $merged['blocked_by'] = $from['blocked_by'];
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $strings = static fn (mixed $list): array => is_array($list) ? array_values(array_map('strval', $list)) : [];
        $fields = static function (mixed $values): array {
            $result = [];

            foreach (self::FIELDS as $field) {
                $value = is_array($values) ? ($values[$field] ?? null) : null;
                $result[$field] = $value === null ? null : (string) $value;
            }

            return $result;
        };

        return new self(
            $fields($data['into_before'] ?? null),
            $fields($data['into_after'] ?? null),
            $strings($data['appointment_ids'] ?? null),
            $strings($data['consent_ids'] ?? null),
            $strings($data['identity_ids'] ?? null),
            $strings($data['alias_ids'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'into_before' => $this->intoBefore,
            'into_after' => $this->intoAfter,
            'appointment_ids' => $this->appointmentIds,
            'consent_ids' => $this->consentIds,
            'identity_ids' => $this->identityIds,
            'alias_ids' => $this->aliasIds,
        ];
    }
}
