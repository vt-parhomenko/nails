<?php

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\ProblemDetails;
use App\Platform\Http\ProblemRenderer;
use App\Platform\Http\Problems\ApiProblem;
use Dedoc\Scramble\Support\ExceptionToResponseExtensions\HttpExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ReflectionClass;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Помилки в openapi.json — як їх насправді віддає ProblemRenderer: application/problem+json зі схемою
 * ProblemDetails і переліком можливих code (замість стандартних {message} Scramble).
 *
 * Розширення зареєстроване в config/scramble.php пізніше за стандартні, тож має пріоритет над ними.
 * Статус і код ApiProblem беруться з констант STATUS і CODE підкласу.
 */
final class ProblemResponses extends HttpExceptionToResponseExtension
{
    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && (
            $type->isInstanceOf(ApiProblem::class)
            || $type->isInstanceOf(ValidationException::class)
            || $type->isInstanceOf(AuthenticationException::class)
            || $type->isInstanceOf(AuthorizationException::class)
            || $type->isInstanceOf(ModelNotFoundException::class)
            || $type->isInstanceOf(RecordsNotFoundException::class)
            || $type->isInstanceOf(HttpException::class)
        );
    }

    /**
     * @param  ObjectType  $type
     */
    public function toResponse(Type $type): ?Response
    {
        [$status, $code] = $this->statusAndCode($type);

        if ($status === null || $code === null) {
            return null;
        }

        return ProblemSchema::response($this->components, $status, ProblemDetails::title($code), [$code]);
    }

    public function reference(ObjectType $type): Reference
    {
        return new Reference('responses', Str::start($type->name, '\\'), $this->components);
    }

    /**
     * @return array{int|null, string|null}
     */
    private function statusAndCode(ObjectType $type): array
    {
        if ($type->isInstanceOf(ApiProblem::class) && class_exists($type->name)) {
            $class = new ReflectionClass($type->name);
            $status = $class->getConstant('STATUS');
            $code = $class->getConstant('CODE');

            return [is_int($status) ? $status : null, is_string($code) ? $code : null];
        }

        $status = match (true) {
            $type->isInstanceOf(ValidationException::class) => 422,
            $type->isInstanceOf(AuthenticationException::class) => 401,
            $type->isInstanceOf(AuthorizationException::class) => 403,
            $type->isInstanceOf(ModelNotFoundException::class), $type->isInstanceOf(RecordsNotFoundException::class),
            $type->isInstanceOf(NotFoundHttpException::class) => 404,
            default => $this->httpStatus($type),
        };

        if ($status === null) {
            return [null, null];
        }

        return [$status, $status === 422 && $type->isInstanceOf(ValidationException::class) ? 'validation_failed' : ProblemRenderer::codeFor($status)];
    }

    private function httpStatus(ObjectType $type): ?int
    {
        // Як у HttpExceptionToResponseExtension: код є лише в узагальненого типу (Generic), напр. з abort(404).
        $templates = property_exists($type, 'templateTypes') && is_array($type->templateTypes) ? $type->templateTypes : [];
        $codeType = count($templates) > 3 ? ($templates[7] ?? null) : ($templates[0] ?? null);

        return $this->getResponseCode($codeType, $type);
    }
}
