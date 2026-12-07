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
use Dedoc\Scramble\Support\Generator\Types\Type;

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
                ->additionalProperties((new ArrayType)->setItems(new StringType)));

        foreach (self::extensions() as $name => $type) {
            $schema->addProperty($name, $type);
        }

        $schema->setRequired(['type', 'title', 'status', 'code']);

        return $components->addSchema(self::NAME, Schema::fromType($schema));
    }

    /**
     * Розширення (RFC 9457, extension members) окремих кодів — поля `extensions` підкласів ApiProblem. Відповіді з одним
     * статусом зливаються в одну (MergeProblemResponses), тож розширення описано в спільній схемі з переліком кодів, що
     * їх віддають. Новий ключ розширення — сюди (OpenApiConformanceTest звіряє справжні відповіді з контрактом).
     *
     * @return array<string, Type>
     */
    public static function extensions(): array
    {
        $alternative = (new ObjectType)
            ->addProperty('start', (new StringType)->format('date-time'))
            ->addProperty('end', (new StringType)->format('date-time'))
            ->addProperty('staff_id', (new StringType)->format('uuid'))
            ->setRequired(['start', 'end', 'staff_id']);
        $link = fn (string ...$fields): ObjectType => tap(new ObjectType, function (ObjectType $object) use ($fields): void {
            foreach ($fields as $field) {
                $object->addProperty($field, new StringType);
            }
            $object->setRequired($fields);
        });

        return [
            'alternatives' => (new ArrayType)->setItems($alternative)->setDescription(
                'Лише `slot_taken` і `slot_not_offered`: до трьох найближчих вікон, які можна запропонувати (у зсуві часового поясу тенанта); порожній список — поблизу вікон немає.',
            ),
            'appointment_status' => (new StringType)->enum(['pending', 'confirmed', 'completed', 'cancelled', 'declined', 'no_show'])->setDescription(
                'Лише `invalid_status_transition`: поточний статус запису (поле `status` зайняте HTTP-статусом) — перечитайте запис.',
            ),
            'combos' => (new ArrayType)->setItems($link('id', 'name'))->setDescription(
                'Лише `service_in_use`: комбо, до яких входить послуга; спершу приберіть її з їхнього складу.',
            ),
            'contacts' => (new ObjectType)
                ->addProperty('phone', (new StringType)->nullable(true))
                ->addProperty('instagram', $link('username', 'url')->nullable(true))
                ->addProperty('viber', $link('url')->nullable(true))
                ->setRequired(['phone', 'instagram', 'viber'])
                ->setDescription('Лише `contact_master`: публічні контакти майстра (незаповнене — `null`).'),
            'min_app_version' => (new IntegerType)->setDescription(
                'Лише `app_update_required`: найменший `versionCode` застосунку, з яким працює API.',
            ),
            'card' => (new ObjectType)->setDescription(
                'Лише `plan_stale`, `plan_expired` і `undo_conflict`: свіжа картка плану (card_schema 1, як `data.card` у `GET /agent/plans/{id}`).',
            ),
            'channel' => (new StringType)->enum(['telegram', 'viber', 'instagram', 'sms'])->setDescription(
                'Лише `channel_unavailable`: канал, яким не вдалося відповісти.',
            ),
            'reason' => (new StringType)->setDescription(
                'Лише `channel_unavailable`: чому — `bot_blocked`, `not_started`, `account_unavailable`, `not_connected`, `client_erased` (ті самі коди, що в `reply_channels` розмови); текст для майстра — `detail`.',
            ),
            'undo_reason' => (new StringType)->enum(['not_last', 'expired', 'already_reverted', 'undo_of_undo', 'not_executed', 'nothing', 'conflict'])->setDescription(
                'Лише `undo_conflict`: чому відкат не виконано; пояснення для майстра — `detail`, пункти — `card`.',
            ),
        ];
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
