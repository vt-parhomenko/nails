<?php

use App\Platform\Security\RedactSecretsInLogs;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Tests\Support\Schema\Seed;

/*
 * Неочікувана помилка БД не несе ПД у журнал (загальний критерій 7 плану, арх. 14.5): ні значень параметрів,
 * які Laravel підставляє в SQL повідомлення QueryException, ні значень рядка з DETAIL PostgreSQL.
 */

beforeEach(function () {
    config([
        'logging.channels.redaction_probe' => [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
            'tap' => [RedactSecretsInLogs::class],
        ],
        'logging.default' => 'redaction_probe',
    ]);
});

/**
 * Вставка клієнта з іменем і телефоном, що падає на обмеженні БД.
 */
function failedClientInsert(Closure $run, string $tenantId, ?string $id = null): QueryException
{
    try {
        $run(fn (Connection $db) => $db->insert(
            'insert into clients (id, tenant_id, display_name, phone_e164) values (?, ?, ?, ?)',
            [$id, $tenantId, 'Ірина Коваль', '+380671234567'],
        ));
    } catch (QueryException $e) {
        return $e;
    }

    throw new RuntimeException('The insert was expected to fail.');
}

/**
 * Звітує про виняток так, як це робить обробник Laravel, і повертає записані рядки журналу.
 *
 * @return list<string>
 */
function reportedLines(Throwable $e): array
{
    report($e);

    /** @var TestHandler $handler */
    $handler = Log::channel('redaction_probe')->getLogger()->getHandlers()[0];

    return array_map(
        fn (LogRecord $record) => (string) json_encode([$record->message, $record->context], JSON_UNESCAPED_UNICODE),
        $handler->getRecords(),
    );
}

it('reports a database error of the tenant connection without the bound values', function () {
    $tenant = Seed::tenant();

    // id = null — порушення NOT NULL у транзакції тенанта під nails_app.
    $e = failedClientInsert(fn (Closure $fn) => app(TenantDb::class)->run($tenant, $fn), $tenant);
    $lines = reportedLines($e);

    expect($e->getMessage())->toContain('values (?, ?, ?, ?)')->not->toContain('Ірина')
        ->and($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('not-null constraint')->toContain('values (?, ?, ?, ?)')
        ->not->toContain('Ірина')->not->toContain('671234567');
});

it('masks the key values PostgreSQL shows a role that bypasses RLS', function () {
    $tenant = Seed::tenant();
    Seed::client($tenant, '+380671234567');

    // nails_ops (BYPASSRLS): на дублікаті телефону сервер повторює в DETAIL ключ разом зі значеннями.
    $e = failedClientInsert(fn (Closure $fn) => $fn(DB::connection('pgsql_ops')), $tenant, (string) Str::uuid7());
    $lines = reportedLines($e);

    expect($e->getMessage())->toContain('DETAIL:  Key (tenant_id, phone_e164)=(')
        ->and($lines[0])->toContain('clients_phone_unique')->toContain('DETAIL:')
        ->not->toContain('Ірина')->not->toContain('671234567');
});
