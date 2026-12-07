<?php

namespace App\Modules\Clients\Exceptions;

use RuntimeException;

/**
 * Версія документа вже опублікована з іншим текстом. Опублікований текст незмінний, бо на його sha256
 * посилаються згоди клієнтів (арх. 4.1, 15.2): змінений текст — це нова версія.
 */
final class ConsentVersionConflict extends RuntimeException
{
    private function __construct(public readonly string $version)
    {
        parent::__construct("Consent document version [{$version}] is already published with a different text.");
    }

    public static function version(string $version): self
    {
        return new self($version);
    }
}
