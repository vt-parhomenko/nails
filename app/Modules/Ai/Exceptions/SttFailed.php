<?php

namespace App\Modules\Ai\Exceptions;

use RuntimeException;

/**
 * Жодна модель STT не дала тексту (арх. 8.3): застосунок пропонує «Спробувати ще», «Ввести текстом» або вбудоване
 * розпізнавання (turn.failed {code: stt_failed}).
 */
final class SttFailed extends RuntimeException
{
    /**
     * @param  list<array{model: string, error: string}>  $attempts
     */
    public function __construct(public readonly array $attempts)
    {
        parent::__construct('Speech recognition failed: '.implode('; ', array_map(
            fn (array $attempt): string => "{$attempt['model']}: {$attempt['error']}",
            $attempts,
        )));
    }
}
