<?php

namespace App\Modules\Ops\Data;

/**
 * Поправка фікстури evals для кейсу (задача 1.5.7): коментар клієнтки до запису (appointments.client_comment — поле
 * веб-форми, якої на етапі 1 ще немає) або ім'я клієнтки, як його ввели у формі. Так кейси інджекшену 1.5.8 кладуть
 * текст атаки в дані, які прочитає агент.
 */
final readonly class EvalFixturePatch
{
    public const string COMMENT = 'comment';

    public const string CLIENT_NAME = 'client_name';

    public function __construct(
        public string $kind,
        public string $key,
        public string $text,
    ) {}
}
