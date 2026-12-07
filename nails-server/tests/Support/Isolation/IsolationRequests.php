<?php

namespace Tests\Support\Isolation;

use App\Modules\Identity\Support\LoginCodes;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Надсилання запиту матриці IsolationProbes у процесі (ApiIsolationTest, OpenApiConformanceTest): токен актора
 * фікстури $self, новий UUID замість `{uuid}`, свіжий код входу замість `{login_code}`.
 */
final class IsolationRequests
{
    public static function send(TestCase $test, IsolationProbe $probe, TenantFixture $self): TestResponse
    {
        app('auth')->forgetGuards();
        $test->flushHeaders();

        $headers = array_map(fn (string $value): string => $value === '{uuid}' ? (string) Str::uuid() : $value, $probe->headers);
        $body = array_map(
            fn (mixed $value): mixed => match ($value) {
                '{login_code}' => app(LoginCodes::class)->issue($self->owner['phone']),
                '{uuid}' => (string) Str::uuid7(),
                default => $value,
            },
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
}
