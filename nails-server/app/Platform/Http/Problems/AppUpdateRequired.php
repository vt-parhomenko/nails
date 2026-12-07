<?php

namespace App\Platform\Http\Problems;

/**
 * Збірка Android-застосунку старша за мінімальну (X-App-Version < api.min_app_version, арх. 7.1).
 * Відповідь містить min_app_version, щоб застосунок міг показати, до якої версії оновитися.
 */
final class AppUpdateRequired extends ApiProblem
{
    public const int STATUS = 426;

    public const string CODE = 'app_update_required';

    public function __construct(int $minAppVersion)
    {
        parent::__construct(self::STATUS, self::CODE, extensions: ['min_app_version' => $minAppVersion]);
    }
}
