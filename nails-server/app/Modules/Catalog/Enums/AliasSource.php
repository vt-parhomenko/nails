<?php

namespace App\Modules\Catalog\Enums;

/**
 * Звідки взялася розмовна назва послуги (service_aliases.source, арх. 4.3): майстер вписав сам або обрав послугу
 * в картці агента на цю фразу (з AI-віхи). Збігається з CHECK колонки (SliceSchemaTest).
 */
enum AliasSource: string
{
    case Manual = 'manual';

    case StaffChoice = 'staff_choice';
}
