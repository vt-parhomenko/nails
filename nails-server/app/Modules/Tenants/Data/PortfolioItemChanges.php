<?php

namespace App\Modules\Tenants\Data;

/**
 * Зміни фото портфоліо (PATCH /portfolio/{id}) за семантикою PATCH: є ключ — поле змінюється (null очищає), немає —
 * лишається як було.
 *
 * @phpstan-type Fields array{caption?: string|null, staff_id?: string|null, service_id?: string|null}
 */
final readonly class PortfolioItemChanges
{
    /**
     * @param  Fields  $fields
     */
    public function __construct(public array $fields = []) {}
}
