<?php

namespace App\Modules\Tenants\Enums;

/**
 * Фіксовані блоки лендінгу, які можна сховати (арх. 11.7). Обкладинка з ім'ям і кнопка «Записатися» є завжди.
 */
enum LandingBlock: string
{
    case About = 'about';
    case Services = 'services';
    case Portfolio = 'portfolio';
    case Contacts = 'contacts';
}
