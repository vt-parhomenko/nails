<?php

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\Middleware\EnsureSupportedAppVersion;
use App\Platform\Http\ProblemDetails;
use App\Platform\Http\Problems\AppUpdateRequired;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/**
 * Те, що додають маршруту middleware, а не код контролера, — у openapi.json:
 * - api.version: заголовок X-App-Version і відповідь 426 app_update_required (арх. 7.1);
 * - abilities: 403 forbidden для токена без потрібної ability (арх. 7.3).
 *
 * 429 для throttle Scramble документує сам (ThrottleRequestsException → ProblemResponses).
 */
final class MiddlewareResponses extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $middleware = $routeInfo->route->gatherMiddleware();
        $components = $this->openApiTransformer->getComponents();

        if ($this->uses($middleware, ['api.version', EnsureSupportedAppVersion::class])) {
            $operation->addParameters([
                Parameter::make(EnsureSupportedAppVersion::HEADER, 'header')
                    ->setSchema(Schema::fromType((new IntegerType)->example(1)))
                    ->description('versionCode збірки Android-застосунку. Збірки, старші за мінімальну, отримують 426.'),
            ]);
            $operation->addResponse(ProblemSchema::response(
                $components,
                AppUpdateRequired::STATUS,
                ProblemDetails::title(AppUpdateRequired::CODE).' Розширення: `min_app_version`',
                [AppUpdateRequired::CODE],
            ));
        }

        if ($this->uses($middleware, ['abilities:*', CheckAbilities::class.':*'])) {
            $operation->addResponse(ProblemSchema::response($components, 403, ProblemDetails::title('forbidden'), ['forbidden']));
        }
    }

    /**
     * @param  array<int, mixed>  $middleware
     * @param  list<string>  $patterns
     */
    private function uses(array $middleware, array $patterns): bool
    {
        foreach ($middleware as $name) {
            if (is_string($name) && Str::is($patterns, $name)) {
                return true;
            }
        }

        return false;
    }
}
