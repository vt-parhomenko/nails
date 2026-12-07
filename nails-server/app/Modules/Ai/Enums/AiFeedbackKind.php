<?php

namespace App\Modules\Ai\Enums;

/**
 * Відгук майстра на роботу агента (ai_feedback.kind, арх. 4.8, 8.10): правка пункту картки, відхилений план чи
 * виправлений розпізнаний текст. Джерело датасетів evals.
 */
enum AiFeedbackKind: string
{
    case Edited = 'edited';
    case Rejected = 'rejected';
    case TranscriptCorrected = 'transcript_corrected';
}
