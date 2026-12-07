<?php

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Problems\AppUpdateRequired;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * api.version — мінімальна збірка Android-застосунку (арх. 7.1).
 *
 * Android надсилає X-App-Version: <versionCode> (ціле число, що зростає з кожною збіркою). Якщо воно менше
 * за api.min_app_version (MIN_APP_VERSION), відповідь — 426 app_update_required з min_app_version.
 * Без заголовка (веб-адмінка, curl) або з нечисловим значенням запит проходить: перевірка лише змушує
 * оновитися старі збірки, а не захищає доступ.
 *
 * Стоїть перед автентифікацією (пріоритет — bootstrap/app.php), тож стара збірка з простроченим токеном
 * отримає 426, а не 401.
 */
final class EnsureSupportedAppVersion
{
    public const string HEADER = 'X-App-Version';

    public function __construct(private readonly Config $config) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $version = $request->headers->get(self::HEADER);
        $minimum = (int) $this->config->get('api.min_app_version', 1);

        if (is_string($version) && preg_match('/^\d{1,9}$/D', $version) === 1 && (int) $version < $minimum) {
            throw new AppUpdateRequired($minimum);
        }

        return $next($request);
    }
}
