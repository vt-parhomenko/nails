<?php

namespace App\Platform\Http\Problems;

/**
 * 412 version_mismatch (арх. 7.1, 7.11): версія з If-Match не збіглася з поточною — ресурс уже змінили (інший пристрій,
 * інший учасник студії, агент). Нічого не змінено; клієнт перечитує ресурс і показує людині свіжі дані.
 *
 * Поточну версію у відповідь свідомо не кладемо: повтор «наосліп» із нею перезаписав би чужі зміни.
 */
final class VersionMismatch extends ApiProblem
{
    public const int STATUS = 412;

    public const string CODE = 'version_mismatch';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE);
    }
}
