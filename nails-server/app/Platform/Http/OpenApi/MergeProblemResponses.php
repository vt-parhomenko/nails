<?php

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\ProblemDetails;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\RouteInfo;
use Throwable;

/**
 * В OpenAPI на один HTTP-статус — одна відповідь, а Scramble при кількох лишає останню. Ця операція (зареєстрована
 * останньою в config/scramble.php) зводить усі problem+json-відповіді з однаковим статусом в одну з переліком
 * усіх можливих code, наприклад 422: validation_failed і login_code_invalid.
 */
final class MergeProblemResponses extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        /** @var array<int|string, list<array{0: Response|Reference, 1: Response}>> $byStatus */
        $byStatus = [];

        foreach ($operation->responses ?? [] as $response) {
            $resolved = $this->resolve($response);

            if ($resolved !== null) {
                $byStatus[$resolved->code ?? 'default'][] = [$response, $resolved];
            }
        }

        $merged = [];

        foreach ($byStatus as $status => $responses) {
            $problems = array_values(array_filter($responses, fn (array $r): bool => isset($r[1]->content[ProblemDetails::CONTENT_TYPE])));

            if (count($problems) < 2 || count($problems) !== count($responses)) {
                // Одна відповідь або не лише problem+json — як є (остання перекриє решту, як і без цього розширення).
                foreach ($responses as [$original]) {
                    $merged[] = $original;
                }

                continue;
            }

            $titles = [];
            $codes = [];

            foreach ($problems as [, $resolved]) {
                [$title, $responseCodes] = ProblemSchema::parseDescription($resolved->description);
                $titles[] = $title;
                $codes = array_merge($codes, $responseCodes);
            }

            $merged[] = ProblemSchema::response(
                $this->openApiTransformer->getComponents(),
                (int) $status,
                implode(' / ', array_values(array_unique($titles))),
                array_values(array_unique($codes)),
            );
        }

        $operation->responses = $merged;
    }

    private function resolve(mixed $response): ?Response
    {
        if ($response instanceof Response) {
            return $response;
        }

        if ($response instanceof Reference) {
            try {
                $resolved = $response->resolve();
            } catch (Throwable) {
                return null;
            }

            return $resolved instanceof Response ? $resolved : null;
        }

        return null;
    }
}
