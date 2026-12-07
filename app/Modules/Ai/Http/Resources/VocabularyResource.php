<?php

namespace App\Modules\Ai\Http\Resources;

use App\Modules\Ai\Data\Vocabulary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/agent/vocabulary (арх. 7.4, 8.3): терміни словника в порядку важливості.
 *
 * @property-read Vocabulary $resource
 */
final class VocabularyResource extends JsonResource
{
    public function __construct(private readonly Vocabulary $vocabulary)
    {
        parent::__construct($vocabulary);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * Терміни (≤ 500, кожен ≤ 50 символів) у порядку важливості: розмовні назви клієнтів, імена клієнтів за
             * близькістю записів, послуги, доменні слова, розмовні форми імен, прізвища. Вбудованому розпізнаванню Android
             * (`EXTRA_BIASING_STRINGS`) — перші 100.
             */
            'terms' => $this->vocabulary->terms,
        ];
    }
}
