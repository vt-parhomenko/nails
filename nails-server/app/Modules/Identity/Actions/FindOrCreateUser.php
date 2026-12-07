<?php

namespace App\Modules\Identity\Actions;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Користувач за телефоном (глобальна таблиця users, арх. 4.1): наявний або новий.
 *
 * Працює на з'єднанні викликача, у його транзакції: tenant:create — на pgsql_ops, майбутній tenant:staff:add —
 * на pgsql під nails_app. Ім'я наявного користувача не перезаписується.
 */
final class FindOrCreateUser
{
    /**
     * @param  string  $phoneE164  уже нормалізований номер (App\Platform\Support\PhoneNumber)
     * @return array{id: string, created: bool}
     */
    public function handle(Connection $db, string $phoneE164, ?string $name = null): array
    {
        $existing = $db->table('users')->where('phone_e164', $phoneE164)->value('id');

        if (is_string($existing)) {
            return ['id' => $existing, 'created' => false];
        }

        $id = (string) Str::uuid7();

        // Паралельний tenant:create з тим самим телефоном не впаде на unique: переможе перший, другий візьме його рядок.
        $inserted = $db->table('users')->insertOrIgnore([
            'id' => $id,
            'phone_e164' => $phoneE164,
            'name' => $name,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        if ($inserted === 1) {
            return ['id' => $id, 'created' => true];
        }

        return ['id' => (string) $db->table('users')->where('phone_e164', $phoneE164)->value('id'), 'created' => false];
    }
}
