<?php

namespace App\Platform\Media;

use RuntimeException;
use Throwable;

/**
 * Файл не вдалося прочитати як зображення (пошкоджений, не той формат): повтор не допоможе.
 */
final class UnreadableImage extends RuntimeException
{
    public static function because(Throwable $previous): self
    {
        return new self('The uploaded file cannot be decoded as an image.', previous: $previous);
    }
}
