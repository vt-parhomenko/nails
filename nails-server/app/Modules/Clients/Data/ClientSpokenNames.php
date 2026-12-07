<?php

namespace App\Modules\Clients\Data;

/**
 * Як майстер може назвати клієнта вголос — для словника розпізнавання мовлення (арх. 8.3, задача 1.5.3).
 *
 * - givenNames — слова імені, які є в довіднику name_variants (канон чи форма), у написанні з картки клієнта;
 * - otherWords — решта слів імені (прізвища, прізвиська), теж як у картці;
 * - colloquialForms — розмовні й російські форми цих імен із довідника («Олена» → «лена», «альона»…), нормалізовані
 *   (нижній регістр, без «є» й апострофів, як у name_variants), без самих імен із картки;
 * - aliases — розмовні назви, які майстер уже обирав для цього клієнта (client_aliases), частіші першими.
 */
final readonly class ClientSpokenNames
{
    /**
     * @param  list<string>  $givenNames
     * @param  list<string>  $otherWords
     * @param  list<string>  $colloquialForms
     * @param  list<string>  $aliases
     */
    public function __construct(
        public string $clientId,
        public array $givenNames,
        public array $otherWords,
        public array $colloquialForms,
        public array $aliases,
    ) {}
}
