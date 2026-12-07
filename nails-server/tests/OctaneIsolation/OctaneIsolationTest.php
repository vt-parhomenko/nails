<?php

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Isolation\IsolationCheck;
use Tests\Support\Isolation\IsolationProbe;
use Tests\Support\Isolation\IsolationProbes;
use Tests\Support\Isolation\TenantFixture;
use Tests\Support\Isolation\TenantTables;

/*
 * Арх. 5.7, п. 7 (задача 1.2.8, CI-джоб octane-isolation-e2e): справжній FrankenPHP з Octane і --workers=1, тож
 * усі запити обробляє той самий PHP-воркер з тими самими з'єднаннями з БД. Тест будує в спільній БД дві повні
 * студії (TenantFixture), шле матрицю IsolationProbes обох тенантів поперемінно (A, B, A, B…), двічі в різному
 * перемішаному порядку, і перевіряє, що жодна відповідь не містить позначок іншого тенанта, а статуси — ті самі, що
 * в тесті в процесі. Серед запитів — винятки посеред транзакції тенанта (404, 409 з точки збереження, 412, 422):
 * наступний запит іншого тенанта після них бачить лише своє. Наприкінці — у PostgreSQL немає транзакцій воркера, що
 * лишилися відкритими, а з'єднань nails_app у воркера щонайбільше два (pgsql і pgsql_audit).
 *
 * Запуск — лише проти сервера з deploy/compose.ci.yaml (profile isolation), адреса — OCTANE_ISOLATION_URL; без неї
 * тест пропускається. Запит запису з чужою послугою проходить Turnstile з тестовими ключами Cloudflare, тож, як
 * і e2e-public, джоб потребує інтернету.
 */

function octaneIsolationUrl(): ?string
{
    $url = getenv('OCTANE_ISOLATION_URL');

    return is_string($url) && $url !== '' ? rtrim($url, '/') : null;
}

function octaneIsolationRequest(TenantFixture $self, IsolationProbe $probe): PendingRequest
{
    $token = match ($probe->actor) {
        IsolationProbe::OWNER => $self->ownerToken,
        IsolationProbe::MASTER => $self->masterToken,
        default => null,
    };
    $headers = array_map(fn (string $value): string => $value === '{uuid}' ? (string) Str::uuid() : $value, $probe->headers);
    // Редиректів не виконуємо: старий slug має відповідати саме 301 (задача 1.3.1).
    $request = Http::baseUrl((string) octaneIsolationUrl())
        ->withoutRedirecting()
        ->timeout(30)
        ->accept($probe->html ? 'text/html' : 'application/json')
        ->withHeaders($headers);

    return $token === null ? $request : $request->withToken($token);
}

/**
 * Сесії PostgreSQL під nails_app з адреси сервера (суперкористувач тестового кластера бачить усі сесії).
 *
 * @return list<object{state: ?string, xact: bool}>
 */
function octaneIsolationSessions(string $serverIp): array
{
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=postgres', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '5432'),
        getenv('DB_TEST_ADMIN_USERNAME') ?: 'nails',
        getenv('DB_TEST_ADMIN_PASSWORD') ?: 'nails',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $statement = $pdo->prepare(<<<'SQL'
        select state, xact_start is not null as xact from pg_stat_activity
         where usename = 'nails_app' and datname = 'nails_test' and client_addr = cast(? as inet)
        SQL);
    $statement->execute([$serverIp]);

    return $statement->fetchAll(PDO::FETCH_OBJ);
}

beforeEach(function () {
    if (octaneIsolationUrl() === null) {
        $this->markTestSkipped('OCTANE_ISOLATION_URL is not set: the test runs against FrankenPHP from deploy/compose.ci.yaml.');
    }
});

it('leaks nothing between two tenants whose requests one Octane worker serves in turn', function () {
    $a = TenantFixture::create($this, 'A');
    $b = TenantFixture::create($this, 'B');
    $markers = [$a->tenant => TenantTables::markers($b->tenant), $b->tenant => TenantTables::markers($a->tenant)];
    $own = fn (TenantFixture $self, TenantFixture $other): array => array_values(array_filter(
        IsolationProbes::between($self, $other),
        fn (IsolationProbe $probe): bool => $probe->e2e,
    ));
    $problems = [];
    $sent = 0;

    foreach ([1208, 5007] as $seed) {
        mt_srand($seed);
        $fromA = $own($a, $b);
        $fromB = $own($b, $a);
        shuffle($fromA);
        shuffle($fromB);

        foreach (array_keys($fromA) as $i) {
            foreach ([[$a, $fromA[$i]], [$b, $fromB[$i]]] as [$self, $probe]) {
                $response = octaneIsolationRequest($self, $probe)
                    ->send($probe->method, $probe->uri, $probe->method === 'GET' ? [] : ['json' => array_map(
                        fn (mixed $value): mixed => $value === '{uuid}' ? (string) Str::uuid7() : $value,
                        $probe->body,
                    )]);
                $sent++;
                $tenant = $self === $a ? 'A' : 'B';

                foreach (IsolationCheck::problems($probe, $response->status(), $response->body(), $markers[$self->tenant]) as $problem) {
                    $problems[] = "round {$seed}, #{$sent}, tenant {$tenant}: {$problem}";
                }
            }
        }
    }

    $serverIp = gethostbyname((string) parse_url((string) octaneIsolationUrl(), PHP_URL_HOST));
    $sessions = octaneIsolationSessions($serverIp);

    expect($problems)->toBe([])
        ->and($sent)->toBeGreaterThan(300)
        // Один воркер: з'єднання pgsql (і, можливо, pgsql_audit) живуть між запитами й не тримають транзакцій.
        ->and(count($sessions))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2)
        ->and(array_values(array_filter($sessions, fn (object $s): bool => $s->xact || str_starts_with((string) $s->state, 'idle in transaction'))))->toBe([]);
});
