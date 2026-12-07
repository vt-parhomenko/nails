<?php

namespace App\Platform\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Lang;

/**
 * Відповідь application/problem+json (RFC 9457, арх. 7.1, 7.11):
 *
 *   {"type": "about:blank", "title": "…", "status": 422, "code": "validation_failed", "detail"?: "…", "errors"?: {…}}
 *
 * - code — машинний код з каталогу арх. 7.11; клієнти розрізняють помилки лише за ним;
 * - title — короткий локалізований текст з resources/lang/uk/problems.php за кодом;
 * - detail — необов'язковий локалізований текст конкретного випадку, без внутрішніх подробиць;
 * - errors — помилки по полях (валідація): {"поле": ["повідомлення", …]};
 * - решта полів — розширення конкретної помилки (наприклад, min_app_version).
 */
final class ProblemDetails
{
    public const string CONTENT_TYPE = 'application/problem+json';

    /**
     * @param  array<string, array<int, string>>  $errors
     * @param  array<string, mixed>  $extensions
     * @param  array<string, mixed>  $headers
     */
    public static function response(
        int $status,
        string $code,
        ?string $detail = null,
        array $errors = [],
        array $extensions = [],
        array $headers = [],
    ): JsonResponse {
        $body = [
            'type' => 'about:blank',
            'title' => self::title($code),
            'status' => $status,
            'code' => $code,
        ];

        if ($detail !== null) {
            $body['detail'] = $detail;
        }

        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        // Розширення не можуть перекрити стандартні поля.
        $body += $extensions;

        return new JsonResponse(
            $body,
            $status,
            array_merge($headers, ['Content-Type' => self::CONTENT_TYPE]),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    public static function title(string $code): string
    {
        $key = "problems.{$code}";
        $title = Lang::has($key) ? Lang::get($key) : Lang::get('problems.http_error');

        return is_string($title) ? $title : $code;
    }
}
