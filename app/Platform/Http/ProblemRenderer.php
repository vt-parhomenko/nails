<?php

namespace App\Platform\Http;

use App\Platform\Http\Middleware\PreventCaching;
use App\Platform\Http\Problems\ApiProblem;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Будь-яка помилка маршрутів /api/* → application/problem+json з полем code (арх. 7.1, 7.11).
 *
 * Підключено в bootstrap/app.php як render-колбек обробника винятків. Колбек отримує виняток уже після
 * prepareException() Laravel: ModelNotFoundException → NotFoundHttpException, AuthorizationException →
 * AccessDeniedHttpException тощо, тож тут достатньо HTTP-статусу.
 *
 * Внутрішні подробиці (повідомлення винятків, SQL) у відповідь не потрапляють; лише з APP_DEBUG=true
 * відповідь 500 містить клас і повідомлення винятку.
 */
final class ProblemRenderer
{
    /**
     * Коди помилок за HTTP-статусом для винятків без власного коду. Разом із CODE підкласів ApiProblem
     * і validation_failed, server_error, http_error це каталог арх. 7.11 (тест — tests/Unit/Http/ProblemCatalogTest.php).
     */
    public const array CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        406 => 'not_acceptable',
        409 => 'conflict',
        413 => 'payload_too_large',
        415 => 'unsupported_media_type',
        419 => 'session_expired',
        422 => 'unprocessable',
        429 => 'too_many_requests',
        503 => 'service_unavailable',
    ];

    public static function handles(Request $request): bool
    {
        // internal/* — службові маршрути середовища eval (evals агента майстра, задача 1.5.7): раннеру теж problem+json;
        // webhooks/* — вебхуки каналів (задача 2.1.1).
        return $request->is('api/*') || $request->is('internal/*') || $request->is('webhooks/*');
    }

    public static function render(Throwable $e, Request $request): ?Response
    {
        // HttpResponseException уже несе готову відповідь.
        if (! self::handles($request) || $e instanceof HttpResponseException) {
            return null;
        }

        $response = match (true) {
            $e instanceof ApiProblem => ProblemDetails::response(
                $e->status, $e->problemCode, $e->detail, $e->errors, $e->extensions, $e->headers,
            ),
            $e instanceof ValidationException => ProblemDetails::response($e->status, 'validation_failed', errors: $e->errors()),
            $e instanceof AuthenticationException => ProblemDetails::response(401, 'unauthenticated'),
            $e instanceof HttpExceptionInterface => ProblemDetails::response(
                $e->getStatusCode(),
                self::codeFor($e->getStatusCode()),
                headers: $e->getHeaders(),
            ),
            default => self::serverError($e),
        };

        // Публічний API: no-store і на помилках, до яких middleware маршруту no.store не доходить — 404 і 405
        // для шляхів поза маршрутами (арх. 7.13).
        if ($request->is('api/public/*')) {
            $response->headers->set('Cache-Control', PreventCaching::VALUE);
        }

        return $response;
    }

    public static function codeFor(int $status): string
    {
        return self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'http_error');
    }

    private static function serverError(Throwable $e): Response
    {
        $extensions = config('app.debug') === true
            ? ['debug' => ['exception' => $e::class, 'message' => $e->getMessage(), 'file' => $e->getFile().':'.$e->getLine()]]
            : [];

        return ProblemDetails::response(500, 'server_error', extensions: $extensions);
    }
}
