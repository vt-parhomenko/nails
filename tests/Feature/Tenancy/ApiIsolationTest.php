<?php

use App\Modules\Identity\Support\LoginCodes;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Isolation\IsolationCheck;
use Tests\Support\Isolation\IsolationProbe;
use Tests\Support\Isolation\IsolationProbes;
use Tests\Support\Isolation\TenantFixture;
use Tests\Support\Isolation\TenantTables;
use Tests\TestCase;

/*
 * Арх. 5.7, п. 3 через API (задача 1.2.8): тенант A не бачить, не змінює й не видаляє дані B через жоден маршрут
 * застосунку — ні за id у шляху, ні за id у фільтрах і тілі, ні пошуком. Обидва тенанти — повні студії
 * (TenantFixture), запити — матриця IsolationProbes від власниці й майстрині A та анонімні запити до публічних
 * сторінок A. Ті самі запити, перемішані між двома тенантами, шле E2E проти справжнього FrankenPHP
 * (tests/OctaneIsolation, CI-джоб octane-isolation-e2e).
 */

/**
 * Сигнатура маршруту «МЕТОД шлях» з параметрами {} (HEAD не рахується: його обслуговує GET).
 *
 * @return list<string>
 */
function isolationRouteSignatures(RoutingRoute $route): array
{
    $uri = preg_replace('/\{[^}]+\}/', '{}', $route->uri()) ?? $route->uri();

    return array_values(array_map(fn (string $method): string => "{$method} {$uri}", array_diff($route->methods(), ['HEAD'])));
}

function sendIsolationProbe(TestCase $test, IsolationProbe $probe, TenantFixture $self): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    $headers = array_map(fn (string $value): string => $value === '{uuid}' ? (string) Str::uuid() : $value, $probe->headers);
    $body = array_map(
        fn (mixed $value): mixed => $value === '{login_code}' ? app(LoginCodes::class)->issue($self->owner['phone']) : $value,
        $probe->body,
    );
    $token = match ($probe->actor) {
        IsolationProbe::OWNER => $self->ownerToken,
        IsolationProbe::MASTER => $self->masterToken,
        IsolationProbe::LOGOUT => $self->logoutToken,
        default => null,
    };

    $request = $token === null ? $test->withHeaders($headers) : $test->withToken($token)->withHeaders($headers);

    return $probe->html ? $request->get($probe->uri) : $request->json($probe->method, $probe->uri, $body);
}

beforeEach(function () {
    // Сторінка запису в процесі — без зібраного фронтенду (у CI-образі public/build немає), як у BookingPageTest.
    $this->withoutVite();
    $this->a = TenantFixture::create($this, 'A');
    $this->b = TenantFixture::create($this, 'B');
});

it('has a probe for every route of the application', function () {
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        // Маршрути пакетів (Horizon, Scramble, сховище, /up) — не дані тенанта.
        if (str_starts_with($route->getActionName(), 'App\\')) {
            array_push($routes, ...isolationRouteSignatures($route));
        }
    }

    $probed = array_map(fn (IsolationProbe $probe): string => $probe->route, IsolationProbes::between($this->a, $this->b));

    expect(array_values(array_diff($routes, $probed)))->toBe([])
        ->and(array_values(array_diff($probed, $routes)))->toBe([])
        ->and(count(array_unique($routes)))->toBeGreaterThan(50);
});

it('gives tenant A no data of tenant B through any route', function () {
    $before = TenantTables::snapshot($this->b->tenant);
    $markers = TenantTables::markers($this->b->tenant);
    $problems = [];
    $bodies = '';

    foreach (IsolationProbes::between($this->a, $this->b) as $probe) {
        $response = sendIsolationProbe($this, $probe, $this->a);
        array_push($problems, ...IsolationCheck::problems($probe, $response->getStatusCode(), (string) $response->getContent(), $markers));
        $bodies .= $response->getContent()."\n";
    }

    expect($problems)->toBe([])
        // Жоден запит A не змінив і не видалив жодного рядка B.
        ->and(TenantTables::snapshot($this->b->tenant))->toBe($before)
        // Контроль: відповіді справді несуть дані A, тож відсутність даних B щось доводить.
        ->and(IsolationCheck::leaks($bodies, $own = [
            $this->a->tenant, $this->a->slug, $this->a->owner['staff'], $this->a->master['staff'], $this->a->client,
            $this->a->ownerAppointment, $this->a->masterAppointment, $this->a->manicure, $this->a->exception, $this->a->period,
        ]))->toBe($own);
});

it('recognises the markers of a tenant in every form a response may carry them', function () {
    // Контроль: перевірка справді знаходить позначки — у JSON з екранованим юнікодом, у HTML і всередині JWT.
    $markers = TenantTables::markers($this->b->tenant);
    $jwtPayload = rtrim(strtr(base64_encode((string) json_encode(['topics' => ["https://example.ua/rt/t/{$this->b->tenant}/s/x"]])), '+/', '-_'), '=');

    expect($markers)->toContain($this->b->tenant, $this->b->slug, $this->b->name, $this->b->client, $this->b->ownerAppointment, $this->b->owner['phone'])
        ->and(IsolationCheck::leaks((string) json_encode(['name' => $this->b->name]), $markers))->toBe([$this->b->name])
        ->and(IsolationCheck::leaks('<div data-x="'.htmlspecialchars($this->b->slug).'">', $markers))->toBe([$this->b->slug])
        ->and(IsolationCheck::leaks('{"token":"eyJhbGciOiJIUzI1NiJ9.'.$jwtPayload.'.sig"}', $markers))->toBe([$this->b->tenant])
        ->and(IsolationCheck::leaks((string) json_encode(['id' => $this->a->client]), $markers))->toBe([]);
});
