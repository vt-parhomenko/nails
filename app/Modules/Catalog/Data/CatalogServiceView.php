<?php

namespace App\Modules\Catalog\Data;

use App\Modules\Catalog\Enums\ServiceKind;

/**
 * Позиція стандартного довідника для форми послуги (арх. 4.3.1): назва й тип-підказка підставляються у форму,
 * синоніми — для пошуку в довіднику.
 */
final readonly class CatalogServiceView
{
    /**
     * @param  list<string>  $synonyms
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public ServiceKind $defaultKind,
        public array $synonyms,
    ) {}
}
