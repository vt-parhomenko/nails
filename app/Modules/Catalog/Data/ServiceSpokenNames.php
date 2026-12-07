<?php

namespace App\Modules\Catalog\Data;

/**
 * Як майстер може назвати послугу вголос — для словника розпізнавання мовлення (арх. 8.3, задача 1.5.3): назва
 * послуги тенанта, розмовні назви майстра (service_aliases, нормалізовані) і синоніми позиції довідника
 * (catalog_services.synonyms: розмовні, суржикові й російські форми, нижній регістр).
 */
final readonly class ServiceSpokenNames
{
    /**
     * @param  list<string>  $aliases
     * @param  list<string>  $synonyms
     */
    public function __construct(
        public string $serviceId,
        public string $name,
        public array $aliases,
        public array $synonyms,
    ) {}
}
