<?php

namespace App\Modules\Clients\Enums;

/**
 * Чим кандидат збігся з тим, як майстер назвав клієнтку (ClientMatcher, арх. 8.5.5): розмовною назвою, яку майстер
 * уже обирав (alias), ім'ям чи прізвищем (name), іншою формою імені з name_variants («Лена» → Олена, variant),
 * схожістю з опискою (fuzzy) чи цифрами телефону (phone).
 */
enum ClientMatchType: string
{
    case Alias = 'alias';
    case Name = 'name';
    case Variant = 'variant';
    case Fuzzy = 'fuzzy';
    case Phone = 'phone';
}
