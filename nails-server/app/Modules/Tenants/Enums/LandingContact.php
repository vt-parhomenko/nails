<?php

namespace App\Modules\Tenants\Enums;

/**
 * Контакти на лендінгу (арх. 11.7): лендінг керує лише показом і порядком, значення — з профілю тенанта (4.2).
 * Telegram — бот майстра, з'являється автоматично після підключення (етап 2).
 */
enum LandingContact: string
{
    case Phone = 'phone';
    case Address = 'address';
    case Instagram = 'instagram';
    case Telegram = 'telegram';
    case Viber = 'viber';
}
