<?php

namespace App\Modules\Ai\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 503 ai_eval_not_allowed (арх. 7.11, 8.2, 8.10; задача 1.5.7): середовище eval не на ключі nonprod (EvalKeyPolicy:
 * key_name, prod_key_hash, no_key, key_label) — кейси не виконуються, доки оточення не виправлено.
 */
final class EvalNotAllowed extends ApiProblem
{
    public const int STATUS = 503;

    public const string CODE = 'ai_eval_not_allowed';

    public function __construct(string $reason)
    {
        parent::__construct(self::STATUS, self::CODE, extensions: ['reason' => $reason]);
    }
}
