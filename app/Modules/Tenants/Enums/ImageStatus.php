<?php

namespace App\Modules\Tenants\Enums;

/**
 * Стан фото лендінгу чи портфоліо (portfolio_items.status, фото в tenant_landing, арх. 11.7): після завантаження —
 * processing, доки задача черги media не зробить варіанти; ready — варіанти є; failed — файл не вдалося прочитати.
 */
enum ImageStatus: string
{
    case Processing = 'processing';
    case Ready = 'ready';
    case Failed = 'failed';
}
