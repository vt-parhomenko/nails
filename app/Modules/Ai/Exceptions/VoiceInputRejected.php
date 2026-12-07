<?php

namespace App\Modules\Ai\Exceptions;

use InvalidArgumentException;

/**
 * Аудіо голосової команди не прийнято (арх. 8.3: M4A до 60 с і 2 MB): empty — порожній файл, too_large — понад 2 MB,
 * too_long — понад 60 с, unsupported_type — формат, якого не приймає STT, no_audio — аудіо вже немає (видалено за
 * строком чи режим device). 1.5.5 перетворює це на 422 POST /agent/turns.
 */
final class VoiceInputRejected extends InvalidArgumentException
{
    public const string EMPTY = 'empty';

    public const string TOO_LARGE = 'too_large';

    public const string TOO_LONG = 'too_long';

    public const string UNSUPPORTED_TYPE = 'unsupported_type';

    public const string NO_AUDIO = 'no_audio';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
