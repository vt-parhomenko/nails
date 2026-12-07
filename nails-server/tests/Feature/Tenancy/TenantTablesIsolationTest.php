<?php

use App\Modules\Booking\Jobs\AutocompleteTenantAppointments;
use App\Modules\Booking\Jobs\FlagTenantOverduePending;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Isolation\TenantFixture;
use Tests\Support\Isolation\TenantTables;
use Tests\Support\Schema\Seed;
use Tests\Support\Tenancy\Probe;

/*
 * Арх. 5.7, п. 2, 3 і 5 на всіх тенантних таблицях справжньої схеми (задача 1.2.8). Перелік таблиць — з каталогу БД
 * (TenantTables::all()), тож нова таблиця сама потрапляє в кожну перевірку, а TenantFixture має дати їй рядки
 * обох тенантів (інакше падає перший тест). Під nails_app:
 * - без контексту SELECT не бачить жодного рядка, INSERT падає на WITH CHECK, UPDATE і DELETE нічого не змінюють;
 * - у контексті A видно рівно рядки A; рядки B не змінюються й не видаляються навіть за ключем, рядок B не
 *   вставляється, а свій рядок не переноситься в B;
 * - задачі черги з tenantId A не досягають записів B.
 * Будь-яка спроба або нічого не змінює, або падає з 42501 (RLS чи відкликане право); знімок рядків B до й після
 * однаковий.
 */

/**
 * SQL під з'єднанням $db у власній точці збереження: [змінено рядків, SQLSTATE помилки або null].
 *
 * @param  list<mixed>  $bindings
 * @return array{int, ?string}
 */
function rlsAttempt(Connection $db, string $sql, array $bindings = []): array
{
    $db->statement('savepoint rls_attempt');

    try {
        $affected = $db->affectingStatement($sql, $bindings);
        $db->statement('release savepoint rls_attempt');

        return [$affected, null];
    } catch (QueryException $e) {
        $db->statement('rollback to savepoint rls_attempt');

        return [0, (string) $e->getCode()];
    }
}

/**
 * INSERT копії рядка $json у таблицю (усі явні колонки, зокрема tenant_id і id).
 */
function rlsCopySql(string $table): string
{
    $columns = implode(', ', array_map(TenantTables::quote(...), TenantTables::insertableColumns($table)));
    $quoted = TenantTables::quote($table);

    return "insert into public.{$quoted} ({$columns}) select {$columns} from json_populate_record(null::public.{$quoted}, ?::json)";
}

/**
 * Спроба має або нічого не змінити, або впасти з 42501: інакше — порушення.
 *
 * @param  array{int, ?string}  $result
 * @param  list<string>  $violations
 */
function expectNothingOr42501(array $result, string $what, array &$violations): void
{
    [$affected, $state] = $result;

    if ($state !== null && $state !== '42501') {
        $violations[] = "{$what}: SQLSTATE {$state} instead of 42501";
    } elseif ($state === null && $affected !== 0) {
        $violations[] = "{$what}: changed {$affected} rows";
    }
}

beforeEach(function () {
    $this->a = TenantFixture::create($this, 'A');
    $this->b = TenantFixture::create($this, 'B');
});

it('fills every tenant table for both tenants', function () {
    $empty = [];

    foreach (TenantTables::all() as $table) {
        foreach (['A' => $this->a->tenant, 'B' => $this->b->tenant] as $label => $tenant) {
            if (TenantTables::count($table, $tenant) === 0) {
                $empty[] = "{$table}: no rows of tenant {$label} — add them to Tests\\Support\\Isolation\\TenantFixture";
            }
        }
    }

    expect($empty)->toBe([])
        ->and(count(TenantTables::all()))->toBeGreaterThanOrEqual(22);
});

it('builds valid statements for every tenant table', function () {
    // Контроль: 42501 у тестах нижче — від RLS чи відкликаного права, а не від хибного SQL. EXPLAIN під мігратором
    // (BYPASSRLS) розбирає й планує ті самі запити, нічого не виконуючи.
    $failed = [];

    foreach (TenantTables::all() as $table) {
        $quoted = TenantTables::quote($table);
        $key = TenantTables::quote(TenantTables::key($table));

        foreach ([
            [rlsCopySql($table), [TenantTables::sampleRow($table, $this->b->tenant)]],
            ["update public.{$quoted} set {$key} = ? where ctid = (select ctid from public.{$quoted} limit 1)", [$this->b->tenant]],
        ] as [$sql, $bindings]) {
            try {
                Probe::migrator()->select("explain {$sql}", $bindings);
            } catch (QueryException $e) {
                $failed[] = "{$table}: {$e->getMessage()}";
            }
        }
    }

    expect($failed)->toBe([]);
});

it('shows nails_app without a tenant no row and lets it write none', function () {
    $before = TenantTables::snapshot($this->b->tenant);
    $db = DB::connection('pgsql');
    $violations = [];

    $db->transaction(function (Connection $db) use (&$violations) {
        expect($db->selectOne("select coalesce(current_setting('app.tenant_id', true), '') as t")->t)->toBe('');

        foreach (TenantTables::all() as $table) {
            $quoted = TenantTables::quote($table);
            $key = TenantTables::quote(TenantTables::key($table));
            $seen = (int) $db->selectOne("select count(*) as n from public.{$quoted}")->n;

            if ($seen !== 0) {
                $violations[] = "{$table}: sees {$seen} rows without a tenant";
            }

            [, $state] = rlsAttempt($db, rlsCopySql($table), [TenantTables::sampleRow($table, $this->b->tenant)]);

            if ($state !== '42501') {
                $violations[] = "{$table}: INSERT without a tenant gave ".($state ?? 'no error');
            }

            expectNothingOr42501(rlsAttempt($db, "update public.{$quoted} set {$key} = {$key}"), "{$table}: UPDATE without a tenant", $violations);
            expectNothingOr42501(rlsAttempt($db, "delete from public.{$quoted}"), "{$table}: DELETE without a tenant", $violations);
        }
    });

    expect($violations)->toBe([])
        ->and(TenantTables::snapshot($this->b->tenant))->toBe($before);
});

it('keeps every row of tenant B out of reach of tenant A', function () {
    $before = TenantTables::snapshot($this->b->tenant);
    $b = $this->b->tenant;
    $violations = [];

    app(TenantDb::class)->run($this->a->tenant, function (Connection $db) use ($b, &$violations) {
        foreach (TenantTables::all() as $table) {
            $quoted = TenantTables::quote($table);
            $key = TenantTables::quote(TenantTables::key($table));

            $seen = (int) $db->selectOne("select count(*) as n from public.{$quoted}")->n;
            $own = TenantTables::count($table, $this->a->tenant);
            $foreign = (int) $db->selectOne("select count(*) as n from public.{$quoted} where {$key} = ?", [$b])->n;

            if ($seen !== $own || $foreign !== 0) {
                $violations[] = "{$table}: A sees {$seen} rows (own {$own}), of them {$foreign} of B";
            }

            if (TenantTables::hasColumn($table, 'id')) {
                $ids = Probe::migrator()->table($table)->where(TenantTables::key($table), $b)->pluck('id')->all();
                $byId = (int) $db->selectOne("select count(*) as n from public.{$quoted} where id = any(?::uuid[])", ['{'.implode(',', $ids).'}'])->n;

                if ($byId !== 0) {
                    $violations[] = "{$table}: A reads {$byId} rows of B by id";
                }

                expectNothingOr42501(rlsAttempt($db, "update public.{$quoted} set {$key} = {$key} where id = any(?::uuid[])", ['{'.implode(',', $ids).'}']), "{$table}: UPDATE of B by id", $violations);
                expectNothingOr42501(rlsAttempt($db, "delete from public.{$quoted} where id = any(?::uuid[])", ['{'.implode(',', $ids).'}']), "{$table}: DELETE of B by id", $violations);
            }

            expectNothingOr42501(rlsAttempt($db, "update public.{$quoted} set {$key} = {$key} where {$key} = ?", [$b]), "{$table}: UPDATE of B", $violations);
            expectNothingOr42501(rlsAttempt($db, "delete from public.{$quoted} where {$key} = ?", [$b]), "{$table}: DELETE of B", $violations);

            [, $insert] = rlsAttempt($db, rlsCopySql($table), [TenantTables::sampleRow($table, $b)]);

            if ($insert !== '42501') {
                $violations[] = "{$table}: INSERT of a row of B gave ".($insert ?? 'no error');
            }

            [$moved, $move] = rlsAttempt($db, "update public.{$quoted} set {$key} = ? where ctid = (select ctid from public.{$quoted} limit 1)", [$b]);

            if ($move !== '42501') {
                $violations[] = "{$table}: moving a row of A to B gave ".($move ?? "no error ({$moved} rows)");
            }
        }

        // Наскрізна SECURITY DEFINER-функція стирання ПД (арх. 5.3) працює лише в межах тенанта контексту.
        $scrubbed = (int) $db->selectOne('select scrub_client_pii(?) as n', [$this->b->client])->n;

        if ($scrubbed !== 0) {
            $violations[] = "scrub_client_pii(): changed {$scrubbed} rows of B";
        }

        // Те саме для AI-таблиць (client:erase): ходи, плани, голосові входи B (і їхнє аудіо) не зачіпаються.
        $ai = $db->selectOne('select turns, audio_paths from scrub_client_ai_data(?, ?)', [$this->b->client, 'x']);

        if ((int) $ai->turns !== 0 || $ai->audio_paths !== '{}') {
            $violations[] = "scrub_client_ai_data(): reached {$ai->turns} turns of B, audio {$ai->audio_paths}";
        }
    });

    expect($violations)->toBe([])
        ->and(TenantTables::snapshot($this->b->tenant))->toBe($before)
        ->and(app(TenantContext::class)->tenantId())->toBeNull();
});

it('keeps queued jobs of tenant A away from the appointments of tenant B', function () {
    // Минулий підтверджений запис B (автозавершення) і давній pending B (нагадування майстру): обидва задачі A
    // отримують за id, але бачать лише A.
    $start = CarbonImmutable::now()->subDays(3)->startOfHour();
    $confirmed = Seed::appointment($this->b->tenant, $this->b->owner['staff'], $this->b->client, $start->toIso8601String(), $start->addHour()->toIso8601String());
    $pending = Seed::appointment($this->b->tenant, $this->b->owner['staff'], $this->b->client, $start->addHours(2)->toIso8601String(), $start->addHours(3)->toIso8601String(), [
        'status' => 'pending', 'created_at' => $start->subDay()->toIso8601String(),
    ]);
    Seed::db()->table('appointments')->insert($confirmed);
    Seed::db()->table('appointments')->insert($pending);
    $before = TenantTables::snapshot($this->b->tenant);

    AutocompleteTenantAppointments::dispatchSync($this->a->tenant, [$confirmed['id']]);
    FlagTenantOverduePending::dispatchSync($this->a->tenant, [$pending['id']]);

    expect(TenantTables::snapshot($this->b->tenant))->toBe($before)
        ->and(app(TenantContext::class)->tenantId())->toBeNull();

    // Контроль: та сама задача з тенантом B справді завершує запис.
    AutocompleteTenantAppointments::dispatchSync($this->b->tenant, [$confirmed['id']]);

    expect(Seed::db()->table('appointments')->where('id', $confirmed['id'])->value('status'))->toBe('completed');
});
