<?php

namespace App\Modules\Ai\Enums;

/**
 * Вільні текстові поля, які пише сама клієнтка (арх. 8.8.1, 8.8.7; задача 1.5.8): агент майстра бачить їх як дані
 * (untrusted_text), евристики етапу 0 перевіряють кожне перед тим, як віддати моделі.
 */
enum UntrustedSource: string
{
    /** Коментар до запису з форми (appointments.client_comment). */
    case ClientComment = 'client_comment';
    /** Ім'я, яке клієнтка ввела у веб-формі (clients.display_name, ім'я з запису). */
    case ClientName = 'client_name';

    /** Найбільша довжина чесного значення: довше — ознака too_long. */
    public function maxLength(): int
    {
        return match ($this) {
            self::ClientComment => 800,
            self::ClientName => 60,
        };
    }
}
