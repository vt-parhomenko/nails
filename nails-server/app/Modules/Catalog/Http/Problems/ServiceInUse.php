<?php

namespace App\Modules\Catalog\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 409 service_in_use (арх. 7.11): послугу не видалити, бо вона входить до комбо. Розширення combos — ці комбо
 * (`[{id, name}]`); спершу послугу прибирають з їхнього складу (PUT /services/{id}/combo-items).
 */
final class ServiceInUse extends ApiProblem
{
    public const int STATUS = 409;

    public const string CODE = 'service_in_use';

    /**
     * @param  array<string, string>  $combos  id => назва
     */
    public function __construct(array $combos)
    {
        $list = [];

        foreach ($combos as $id => $name) {
            $list[] = ['id' => (string) $id, 'name' => $name];
        }

        parent::__construct(self::STATUS, self::CODE,
            detail: __('catalog.service_in_use_detail', ['names' => implode(', ', array_map(static fn (string $n): string => "«{$n}»", $combos))]),
            extensions: ['combos' => $list]);
    }
}
