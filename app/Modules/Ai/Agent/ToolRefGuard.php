<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Enums\AgentRefType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Короткі ref сесії агента (арх. 8.0 п. 2, 8.5.3, agent_refs; задача 1.5.5): модель бачить і передає лише c3, a7, s2,
 * m1, а не uuid. Ref видає сервер у межах сесії (agent_sessions): той самий об'єкт у сесії — той самий ref, нумерація
 * за видом іде далі (c1, c2…). ref, якого сесія не видавала (вигаданий чи з іншої сесії), не розв'язується — інструмент
 * відповідає помилкою unknown_ref, і модель може виправитися. Видимість самого об'єкта (чужий запис чи клієнт) ще раз
 * перевіряє інструмент через контракти модулів.
 *
 * Працює в транзакції тенанта викликача (TenantDb::run інструмента чи промпту); мапа сесії кешується на хід.
 */
final class ToolRefGuard
{
    /** @var array<string, array{type: AgentRefType, id: string}>|null ref → об'єкт */
    private ?array $byRef = null;

    /** @var array<string, string> «тип:id» → ref */
    private array $byEntity = [];

    public function __construct(
        public readonly string $tenantId,
        public readonly string $sessionId,
        private readonly CarbonImmutable $expiresAt,
    ) {}

    /**
     * ref для кожного об'єкта (видає нові за потреби) у порядку $entityIds.
     *
     * @param  list<string>  $entityIds
     * @return array<string, string> id → ref
     */
    public function refs(Connection $db, AgentRefType $type, array $entityIds): array
    {
        $this->load($db);
        $missing = array_values(array_unique(array_filter($entityIds, fn (string $id): bool => ! isset($this->byEntity[$type->value.':'.$id]))));

        for ($attempt = 0; $missing !== [] && $attempt < 3; $attempt++) {
            $next = $this->maxNumber($type) + 1;
            $rows = [];

            foreach ($missing as $i => $id) {
                $rows[] = [
                    'tenant_id' => $this->tenantId,
                    'session_id' => $this->sessionId,
                    'ref' => $type->prefix().($next + $i),
                    'entity_type' => $type->value,
                    'entity_id' => $id,
                    'expires_at' => $this->expiresAt->utc()->format('Y-m-d H:i:s.uP'),
                ];
            }

            // Паралельний хід тієї самої сесії (скасований, що ще дописує) міг зайняти номер — тоді перечитуємо й пробуємо ще.
            $db->table('agent_refs')->insertOrIgnore($rows);
            $this->byRef = null;
            $this->load($db);
            $missing = array_values(array_filter($missing, fn (string $id): bool => ! isset($this->byEntity[$type->value.':'.$id])));
        }

        $result = [];

        foreach ($entityIds as $id) {
            if (isset($this->byEntity[$type->value.':'.$id])) {
                $result[$id] = $this->byEntity[$type->value.':'.$id];
            }
        }

        return $result;
    }

    public function ref(Connection $db, AgentRefType $type, string $entityId): string
    {
        return $this->refs($db, $type, [$entityId])[$entityId] ?? throw new \RuntimeException('A session ref could not be issued.');
    }

    /**
     * id об'єкта за ref, якщо сесія видала цей ref саме для такого виду; інакше null (вигаданий, чужий чи іншого виду).
     */
    public function resolve(Connection $db, AgentRefType $type, mixed $ref): ?string
    {
        if (! is_string($ref) || preg_match('/^[a-z][0-9]{1,5}$/', trim($ref)) !== 1) {
            return null;
        }

        $this->load($db);
        $entry = $this->byRef[trim($ref)] ?? null;

        return $entry !== null && $entry['type'] === $type ? $entry['id'] : null;
    }

    private function maxNumber(AgentRefType $type): int
    {
        $max = 0;

        foreach (array_keys($this->byRef ?? []) as $ref) {
            if (str_starts_with($ref, $type->prefix())) {
                $max = max($max, (int) substr($ref, 1));
            }
        }

        return $max;
    }

    private function load(Connection $db): void
    {
        if ($this->byRef !== null) {
            return;
        }

        $this->byRef = [];
        $this->byEntity = [];

        foreach ($db->table('agent_refs')->where('session_id', $this->sessionId)->get(['ref', 'entity_type', 'entity_id']) as $row) {
            /** @var stdClass $row */
            $type = AgentRefType::from((string) $row->entity_type);
            $this->byRef[(string) $row->ref] = ['type' => $type, 'id' => (string) $row->entity_id];
            $this->byEntity[$type->value.':'.$row->entity_id] = (string) $row->ref;
        }
    }
}
