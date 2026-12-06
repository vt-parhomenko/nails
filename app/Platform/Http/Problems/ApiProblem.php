<?php

namespace App\Platform\Http\Problems;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * Очікувана помилка API з машинним кодом (арх. 7.1, 7.11): ProblemRenderer віддає її як application/problem+json.
 *
 * Конкретні помилки — підкласи з константами STATUS і CODE: за ними генератор OpenAPI (Scramble) документує
 * відповідь, а клієнти розрізняють помилки за полем code, а не за текстом. Це не збій, тож у журнал не пишеться.
 */
abstract class ApiProblem extends RuntimeException implements ShouldntReport
{
    /**
     * @param  string|null  $detail  локалізований текст для людини (не внутрішні подробиці)
     * @param  array<string, list<string>>  $errors  помилки по полях, як у валідації
     * @param  array<string, mixed>  $extensions  додаткові поля відповіді (RFC 9457, extension members)
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        public readonly ?string $detail = null,
        public readonly array $errors = [],
        public readonly array $extensions = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($problemCode);
    }
}
