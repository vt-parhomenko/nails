<?php

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\ProblemDetails;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;

/**
 * Схема application/problem+json для openapi.json (арх. 7.1, 7.11) — та сама форма, що віддає ProblemDetails.
 * Лише для генерації контракту (dedoc/scramble — dev-залежність); у рантаймі застосунку не використовується.
 */
final class ProblemSchema
{
    public const string NAME = 'ProblemDetails';

    public static function reference(Components $components): Reference
    {
        if ($components->hasSchema(self::NAME)) {
            return $components->getSchemaReference(self::NAME);
        }

        $schema = (new ObjectType)
            ->addProperty('type', (new StringType)->setDescription('Завжди `about:blank`.')->example('about:blank'))
            ->addProperty('title', (new StringType)->setDescription('Короткий локалізований опис помилки.'))
            ->addProperty('status', (new IntegerType)->setDescription('HTTP-статус.'))
            ->addProperty('code', (new StringType)->setDescription('Машинний код помилки (каталог арх. 7.11); клієнт розрізняє помилки лише за ним.'))
            ->addProperty('detail', (new StringType)->setDescription('Локалізоване пояснення конкретного випадку, якщо є.'))
            ->addProperty('errors', (new ObjectType)
                ->setDescription('Помилки по полях запиту: поле → повідомлення.')
                ->additionalProperties((new ArrayType)->setItems(new StringType)))
            ->setRequired(['type', 'title', 'status', 'code']);

        return $components->addSchema(self::NAME, Schema::fromType($schema));
    }

    /**
     * @param  list<string>  $codes  можливі значення code для цієї відповіді
     */
    public static function response(Components $components, int $status, string $description, array $codes): Response
    {
        $description = $codes === [] ? $description : $description.' (`code`: '.implode(', ', array_map(fn (string $c): string => "`{$c}`", $codes)).')';

        return Response::make($status)
            ->setDescription($description)
            ->setContent(ProblemDetails::CONTENT_TYPE, self::reference($components));
    }

    /**
     * Зворотне до response(): опис і перелік code з опису відповіді.
     *
     * @return array{string, list<string>}
     */
    public static function parseDescription(string $description): array
    {
        if (preg_match('/^(.*) \(`code`: ([^()]*)\)$/s', $description, $m) !== 1) {
            return [$description, []];
        }

        preg_match_all('/`([^`]+)`/', $m[2], $codes);

        return [$m[1], $codes[1]];
    }
}
