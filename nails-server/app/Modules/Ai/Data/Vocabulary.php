<?php

namespace App\Modules\Ai\Data;

/**
 * Словник підказок розпізнавання мовлення учасника (VocabularyBuilder, арх. 8.3) для GET /api/v1/agent/vocabulary.
 */
final readonly class Vocabulary
{
    /**
     * @param  list<string>  $terms
     */
    public function __construct(public array $terms) {}
}
