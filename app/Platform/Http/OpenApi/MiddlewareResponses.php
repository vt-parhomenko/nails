<?php

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\Middleware\EnsureIdempotency;
use App\Platform\Http\Middleware\EnsureSupportedAppVersion;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\ProblemDetails;
use App\Platform\Http\Problems\AppUpdateRequired;
use App\Platform\Http\Problems\IdempotencyKeyReuse;
use App\Platform\Http\Problems\IfMatchRequired;
use App\Platform\Http\Problems\VersionMismatch;
use App\Platform\Tenancy\Middleware\TenantFromSlug;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/**
 * Те, що додають маршруту middleware, а не код контролера, — у openapi.json:
 * - api.version: заголовок X-App-Version і відповідь 426 app_update_required (арх. 7.1);
 * - abilities: 403 forbidden для токена без потрібної ability (арх. 7.3);
 * - tenant.slug: 404 not_found для невідомого чи неактивного тенанта (арх. 5.5, 7.5);
 * - idempotent: обов'язковий заголовок Idempotency-Key і 422 idempotency_key_reuse (арх. 7.8);
 * - if.match: обов'язковий заголовок If-Match з версією, 428 precondition_required і 412 version_mismatch (арх. 7.1);
 *   if.match:optional — те саме, але заголовок необов'язковий (дії із записом, задача 1.2.5).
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

        if ($this->uses($middleware, ['tenant.slug', TenantFromSlug::class])) {
            $operation->addResponse(ProblemSchema::response(
                $components,
                404,
                ProblemDetails::title('not_found').' Немає активного тенанта з таким slug',
                ['not_found'],
            ));
        }

        if ($this->uses($middleware, ['idempotent:*', EnsureIdempotency::class.':*'])) {
            $operation->addParameters([
                Parameter::make(EnsureIdempotency::HEADER, 'header')
                    ->required(true)
                    ->setSchema(Schema::fromType((new StringType)->format('uuid')))
                    ->description('Новий UUID для кожного нового запиту; той самий — для повтору (отримаєте збережену відповідь з `Idempotent-Replayed: true`).'),
            ]);
            $operation->addResponse(ProblemSchema::response(
                $components,
                IdempotencyKeyReuse::STATUS,
                ProblemDetails::title(IdempotencyKeyReuse::CODE),
                [IdempotencyKeyReuse::CODE],
            ));
        }

        $optionalIfMatch = $this->uses($middleware, ['if.match:'.RequireIfMatch::OPTIONAL, RequireIfMatch::class.':'.RequireIfMatch::OPTIONAL]);

        if ($optionalIfMatch || $this->uses($middleware, ['if.match', RequireIfMatch::class])) {
            $operation->addParameters([
                Parameter::make(RequireIfMatch::HEADER, 'header')
                    ->required(! $optionalIfMatch)
                    ->setSchema(Schema::fromType((new IntegerType)->example(1)))
                    ->description($optionalIfMatch
                        ? 'Необов\'язковий: поле `version` останньої відповіді з цим ресурсом. Якщо його передано, а ресурс тим часом змінили — 412 `version_mismatch`: перечитайте його.'
                        : 'Поле `version` останньої відповіді з цим ресурсом. Якщо ресурс тим часом змінили — 412 `version_mismatch`: перечитайте його.'),
            ]);
            $operation->addResponse(ProblemSchema::response(
                $components,
                IfMatchRequired::STATUS,
                ProblemDetails::title(IfMatchRequired::CODE).($optionalIfMatch ? ' Заголовок If-Match не число' : ' Немає заголовка If-Match або він не число'),
                [IfMatchRequired::CODE],
            ));
            $operation->addResponse(ProblemSchema::response(
                $components,
                VersionMismatch::STATUS,
                ProblemDetails::title(VersionMismatch::CODE),
                [VersionMismatch::CODE],
            ));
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
