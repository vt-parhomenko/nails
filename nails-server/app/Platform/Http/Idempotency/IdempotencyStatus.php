<?php

namespace App\Platform\Http\Idempotency;

/**
 * Стан ключа ідемпотентності (idempotency_keys.status, арх. 4.10, 7.8). Перелік збігається з CHECK-обмеженням
 * колонки (тест звіряє їх).
 */
enum IdempotencyStatus: string
{
    /** Запит із цим ключем виконується; рядок заблоковано його транзакцією. */
    case InProgress = 'in_progress';

    /** Запит виконано успішно (статус < 400): збережену відповідь повертаємо на повтори. */
    case Completed = 'completed';
}
