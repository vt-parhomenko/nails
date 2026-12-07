<?php

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Idempotency\IdempotencyStatus;
use App\Platform\Http\Problems\IdempotencyKeyReuse;
use App\Platform\Tenancy\ActorType;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * idempotent:{scope} — обов'язковий заголовок Idempotency-Key: <uuid> і повтор збереженої відповіді (арх. 7.8).
 *
 * Працює в транзакції тенанта на весь запит (tenant.slug / tenant.token): стоїть після них і після throttle
 * (пріоритет — bootstrap/app.php). У тій самій транзакції:
 *
 *   INSERT INTO idempotency_keys (…, 'in_progress') ON CONFLICT (tenant_id, scope, key) DO SELECT FOR UPDATE RETURNING *
 *
 * - повернувся наш request_id — запит новий: виконуємо його; відповідь зі статусом < 400 зберігається в рядку й
 *   комітиться разом із даними; помилка (409, 422…) відкочується разом із ключем, і повтор оцінюється заново;
 * - чужий request_id: якщо інша транзакція з цим ключем ще триває, FOR UPDATE чекає її коміту; той самий відбиток
 *   запиту — повертаємо збережену відповідь (заголовок Idempotent-Replayed: true), інший — 422 idempotency_key_reuse;
 * - ключ, старший за 24 год (ще не прибраний retention), вважається новим.
 *
 * Відбиток — SHA-256 методу, шляху й канонічного JSON усіх вхідних полів, крім IGNORED_FIELDS: одноразовий токен
 * Turnstile віджет може оновити між спробами, а сам запит від цього не змінюється (повторна перевірка з тим самим
 * ключем безпечна, арх. 7.8). В API майстра (tenant.token) до відбитка додається членство актора: той самий ключ
 * іншого учасника студії дає 422 idempotency_key_reuse, а не чужу збережену відповідь.
 *
 * Потрібна транзакція тенанта на весь запит (tenant.slug, tenant.token). Маршрути tenant.manual (довгі, з
 * зовнішніми API між блоками БД) цим middleware не користуються: там ідемпотентність тримає сама Action
 * (наприклад, UNIQUE (user_id, client_turn_id) ходів агента, арх. 7.8).
 */
final readonly class EnsureIdempotency
{
    public const string HEADER = 'Idempotency-Key';

    public const string REPLAYED_HEADER = 'Idempotent-Replayed';

    /** Поля, що не входять у відбиток запиту. */
    public const array IGNORED_FIELDS = ['turnstile_token'];

    public function __construct(
        private TenantContext $context,
        private DatabaseManager $db,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $tenantId = $this->context->requireTenantId();
        $db = $this->db->connection(TenantDb::CONNECTION);

        if ($db->transactionLevel() < 1) {
            throw new LogicException('Idempotency keys are written only inside the tenant transaction of the request.');
        }

        $key = $this->key($request);
        $requestId = (string) Str::uuid();
        $fingerprint = $this->fingerprint($request);

        $row = $db->selectOne(<<<'SQL'
            insert into idempotency_keys (tenant_id, scope, key, request_id, request_sha256, status, created_at, updated_at)
            values (?, ?, ?, ?, ?, ?, now(), now())
            on conflict (tenant_id, scope, key) do select for update
            returning id, request_id, request_sha256, status, response_status, response_body, expires_at <= now() as expired
            SQL, [$tenantId, $scope, $key, $requestId, $fingerprint, IdempotencyStatus::InProgress->value]);

        $stored = is_object($row) ? get_object_vars($row) : throw new LogicException('The idempotency key row was not returned.');
        $rowId = (string) $stored['id'];

        if ($stored['request_id'] !== $requestId) {
            if ($stored['expired'] === true) {
                $this->takeOver($db, $rowId, $requestId, $fingerprint);
            } elseif (! hash_equals((string) $stored['request_sha256'], $fingerprint)) {
                throw new IdempotencyKeyReuse;
            } elseif ($stored['status'] === IdempotencyStatus::Completed->value) {
                return $this->replay((int) $stored['response_status'], is_string($stored['response_body']) ? $stored['response_body'] : null);
            } else {
                // Не буває: FOR UPDATE дочікується завершення транзакції, що вставила ключ.
                throw new ConflictHttpException;
            }
        }

        $response = $next($request);

        if ($response->getStatusCode() < 400) {
            $db->update(
                'update idempotency_keys set status = ?, response_status = ?, response_body = ?::jsonb, updated_at = now() where id = ?',
                [
                    IdempotencyStatus::Completed->value,
                    $response->getStatusCode(),
                    $response instanceof JsonResponse ? $response->getContent() : null,
                    $rowId,
                ],
            );
        }

        return $response;
    }

    private function key(Request $request): string
    {
        $key = $request->header(self::HEADER);

        if (! is_string($key) || ! Str::isUuid($key)) {
            throw ValidationException::withMessages([
                'idempotency_key' => __('validation.custom.idempotency_key.uuid', ['header' => self::HEADER]),
            ]);
        }

        return strtolower($key);
    }

    private function fingerprint(Request $request): string
    {
        $input = $request->all();

        foreach (self::IGNORED_FIELDS as $field) {
            unset($input[$field]);
        }

        $parts = [$request->method(), '/'.ltrim($request->path(), '/'), self::canonical($input)];
        $actor = $this->context->actor();

        if ($actor !== null && $actor->type === ActorType::Membership) {
            $parts[] = 'membership:'.$actor->id;
        }

        $canonical = json_encode(
            $parts,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $canonical);
    }

    /**
     * Ключі об'єктів за абеткою на всіх рівнях; порядок елементів списків зберігається.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }

    private function takeOver(Connection $db, string $id, string $requestId, string $fingerprint): void
    {
        $db->update(<<<'SQL'
            update idempotency_keys
               set request_id = ?, request_sha256 = ?, status = ?, response_status = null, response_body = null,
                   expires_at = now() + interval '24 hours', updated_at = now()
             where id = ?
            SQL, [$requestId, $fingerprint, IdempotencyStatus::InProgress->value, $id]);
    }

    private function replay(int $status, ?string $body): Response
    {
        $headers = [self::REPLAYED_HEADER => 'true'];

        // Перекодовуємо тими самими прапорцями, що й первинну відповідь (jsonb віддає текст у власному форматі);
        // об'єкти лишаються об'єктами ({} не стає []). Порядок ключів — як у jsonb, а не як в оригіналі.
        return $body === null
            ? new Response('', $status, $headers)
            : new JsonResponse(json_decode($body, flags: JSON_THROW_ON_ERROR), $status, $headers);
    }
}
