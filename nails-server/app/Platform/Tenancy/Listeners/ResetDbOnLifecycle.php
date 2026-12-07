<?php

namespace App\Platform\Tenancy\Listeners;

use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Laravel\Octane\Events\RequestTerminated;
use PDO;
use Throwable;

/**
 * Запобіжник життєвого циклу (арх. 5.4).
 *
 * Воркери Octane і Horizon тримають з'єднання з БД між запитами й задачами. Перед кожною операцією
 * (Octane RequestReceived, TaskReceived, TickReceived; Queue Looping і JobProcessing), а для витоків
 * транзакцій ще й одразу після відповіді (RequestTerminated — щоб раніше звільнити блокування):
 * - якщо на pgsql чи pgsql_audit лишилася відкрита транзакція (баг), обидва з'єднання закриваються
 *   (DB::purge): сервер відкочує транзакцію разом із set_config(..., true), наступне звернення відкриє
 *   чисте з'єднання;
 * - інакше на вже відкритих з'єднаннях скидається сесійне значення app.tenant_id
 *   (set_config('app.tenant_id', '', false)) — на випадок, якщо хтось поставив його поза TenantDb.
 * Нових з'єднань слухач не відкриває.
 *
 * Синхронні задачі (SyncJob) пропускаємо: вони виконуються всередині запиту чи задачі, що їх поставила,
 * і можуть легально жити в її транзакції.
 */
final class ResetDbOnLifecycle
{
    /** @var list<string> */
    public const array CONNECTIONS = [TenantDb::CONNECTION, TenantDb::AUDIT_CONNECTION];

    public function __construct(private readonly DatabaseManager $db) {}

    public function handle(object $event): void
    {
        if ($event instanceof JobProcessing && $event->job instanceof SyncJob) {
            return;
        }

        $open = array_intersect_key($this->db->getConnections(), array_flip(self::CONNECTIONS));

        foreach ($open as $connection) {
            if ($this->inTransaction($connection)) {
                Log::warning('Database transaction leaked past the end of an operation; connections purged.', [
                    'connection' => $connection->getName(),
                    'event' => $event::class,
                ]);

                $this->purgeAll();

                return;
            }
        }

        // Після відповіді лише прибираємо витоки транзакцій; сесійне значення скине старт наступної операції.
        if ($event instanceof RequestTerminated) {
            return;
        }

        foreach ($open as $connection) {
            if (! $connection->getRawPdo() instanceof PDO) {
                continue;
            }

            try {
                $connection->selectOne("select set_config('app.tenant_id', '', false)");
            } catch (Throwable) {
                $this->purgeAll();

                return;
            }
        }
    }

    private function inTransaction(Connection $connection): bool
    {
        if ($connection->transactionLevel() > 0) {
            return true;
        }

        // Транзакція, відкрита в обхід Laravel (сирий BEGIN), лічильнику не видна, а PDO — видна.
        $pdo = $connection->getRawPdo();

        return $pdo instanceof PDO && $pdo->inTransaction();
    }

    /**
     * Connection::disconnect() у Laravel 13 сам прибирає з db.transactions записи втраченої транзакції
     * разом з її after-commit колбеками (перевіряє LifecycleGuardTest).
     */
    private function purgeAll(): void
    {
        foreach (self::CONNECTIONS as $name) {
            $this->db->purge($name);
        }
    }
}
