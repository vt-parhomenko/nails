<?php

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\TenantMismatch;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Єдиний спосіб працювати з тенантними даними (арх. 5.4).
 *
 * Тенант ставиться в PostgreSQL через set_config('app.tenant_id', <id>, true): значення живе лише до кінця
 * поточної транзакції, тож після коміту чи відкату з'єднання знову «нічиє», а RLS повертає 0 рядків.
 * Поза транзакцією TenantDb тенанта не ставить ніколи. Транзакцію, у якій код лишив незакриту вкладену
 * (beginTransaction() без commit()), TenantDb відкочує повністю й кидає LogicException, а не комітить.
 *
 * Scoped, бо тримає TenantContext поточного запиту чи задачі.
 */
#[Scoped]
final class TenantDb
{
    public const string CONNECTION = 'pgsql';

    public const string AUDIT_CONNECTION = 'pgsql_audit';

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly TenantContext $context,
    ) {}

    /**
     * Коротка top-level транзакція з контекстом тенанта на з'єднанні pgsql.
     * Усередині вже відкритої транзакції — лише якщо вона належить тому самому тенанту.
     *
     * @template TResult
     *
     * @param  Closure(Connection): TResult  $fn
     * @return TResult
     */
    public function run(string $tenantId, Closure $fn): mixed
    {
        return $this->runOn(self::CONNECTION, $tenantId, $fn);
    }

    /**
     * Те саме на окремому з'єднанні pgsql_audit: запис комітиться одразу й переживає відкат
     * основної транзакції запиту (наприклад, аудит спроби запису від заблокованого клієнта).
     *
     * @template TResult
     *
     * @param  Closure(Connection): TResult  $fn
     * @return TResult
     */
    public function audit(string $tenantId, Closure $fn): mixed
    {
        return $this->runOn(self::AUDIT_CONNECTION, $tenantId, $fn);
    }

    /**
     * Режим «вся HTTP-відповідь в одній транзакції»: коміт, якщо статус < 400, інакше відкат.
     * Має відкривати найзовнішню транзакцію з'єднання pgsql.
     *
     * Тіло StreamedResponse виконується вже після коміту, поза контекстом тенанта (RLS поверне 0 рядків):
     * такі відповіді будують дані заздалегідь або працюють у режимі tenant.manual.
     *
     * @param  Closure(Request): mixed  $next
     */
    public function wrapRequest(string $tenantId, Request $request, Closure $next): Response
    {
        TenantContext::assertValidId($tenantId);

        $connection = $this->db->connection(self::CONNECTION);

        if ($connection->transactionLevel() > 0) {
            throw new LogicException('TenantDb::wrapRequest() must open the outermost transaction.');
        }

        return $this->context->within($tenantId, fn (): Response => $this->transaction(
            $connection,
            $tenantId,
            function () use ($request, $next): Response {
                $response = $next($request);

                if (! $response instanceof Response) {
                    throw new LogicException('The request pipeline must return a response.');
                }

                return $response;
            },
            commitIf: fn (Response $response): bool => $response->getStatusCode() < 400,
        ));
    }

    /**
     * @template TResult
     *
     * @param  Closure(Connection): TResult  $fn
     * @return TResult
     */
    private function runOn(string $name, string $tenantId, Closure $fn): mixed
    {
        TenantContext::assertValidId($tenantId);

        $connection = $this->db->connection($name);

        return $this->context->within($tenantId, function () use ($connection, $tenantId, $fn): mixed {
            if ($connection->transactionLevel() > 0) {
                $this->assertBoundTo($connection, $tenantId);

                return $fn($connection);
            }

            return $this->transaction($connection, $tenantId, fn (): mixed => $fn($connection));
        });
    }

    /**
     * Найзовнішня транзакція з тенантом: BEGIN → set_config → $body → COMMIT (або ROLLBACK, якщо так
     * вирішить $commitIf). На будь-якій помилці — повний відкат до рівня 0.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $body
     * @param  (Closure(TResult): bool)|null  $commitIf
     * @return TResult
     */
    private function transaction(Connection $connection, string $tenantId, Closure $body, ?Closure $commitIf = null): mixed
    {
        $connection->beginTransaction();

        try {
            $connection->selectOne("select set_config('app.tenant_id', ?, true)", [$tenantId]);

            $result = $body();

            if ($connection->transactionLevel() !== 1) {
                throw new LogicException('A nested transaction was left open inside a tenant transaction.');
            }

            if ($commitIf === null || $commitIf($result)) {
                $connection->commit();
            } else {
                $connection->rollBack(0);
            }
        } catch (Throwable $e) {
            $this->rollBackOrDisconnect($connection);

            throw $e;
        }

        return $result;
    }

    /**
     * Повний відкат, а якщо й він не вдався (з'єднання обірвалося, коміт уже зламав транзакцію) —
     * закрити з'єднання: сервер сам відкотить транзакцію, а наступне звернення відкриє нове з'єднання
     * без контексту. Початковий виняток важливіший.
     */
    private function rollBackOrDisconnect(Connection $connection): void
    {
        try {
            $connection->rollBack(0);
        } catch (Throwable) {
            $this->db->purge($connection->getName());
        }

        if ($connection->transactionLevel() > 0) {
            $this->db->purge($connection->getName());
        }
    }

    private function assertBoundTo(Connection $connection, string $tenantId): void
    {
        $row = $connection->selectOne("select current_setting('app.tenant_id', true) as tenant_id");

        if (! is_object($row) || ($row->tenant_id ?? null) !== $tenantId) {
            throw TenantMismatch::transaction();
        }
    }
}
