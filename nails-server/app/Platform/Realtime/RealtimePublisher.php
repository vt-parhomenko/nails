<?php

namespace App\Platform\Realtime;

/**
 * Публікація подій realtime (арх. 7.7). Викликається лише із задачі черги PublishRealtimeUpdate: збій хаба не ламає
 * зміну даних, а SSE не є джерелом істини — після перепідключення клієнт дочитує стан через REST.
 */
interface RealtimePublisher
{
    /**
     * Опублікувати оновлення. Виняток — спробувати ще раз (повтори задачі).
     */
    public function publish(RealtimeUpdate $update): void;
}
