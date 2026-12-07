<?php

use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ActiveMembershipResolver;
use App\Platform\Tenancy\Contracts\MembershipResolver;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Schema\Seed;
use Tests\Support\Tenancy\Probe;

/*
 * Ядро тенантності з 1.1.2 на справжніх моделях (задача 1.1.3, арх. 5.4, 5.5, 7.3): токен Sanctum із tenant_id,
 * auth:sanctum поза транзакцією, далі tenant.token — тенант із токена, перевірка активного членства
 * (ActiveMembershipResolver) і вся відповідь у транзакції тенанта.
 */

beforeEach(function () {
    $this->tenant = Seed::tenant();
    $this->userId = Seed::user();
    $this->membership = Seed::membership($this->tenant, $this->userId, Seed::staff($this->tenant, $this->userId));
    $this->user = User::query()->findOrFail($this->userId);

    Route::middleware(['auth:sanctum', 'tenant.token'])->get('/_test/me', function () {
        $context = app(TenantContext::class);

        return [
            'tenant' => $context->tenantId(),
            'actor' => $context->actor()?->id,
            'session' => Probe::session(),
            'user' => request()->user()?->getAuthIdentifier(),
        ];
    });
});

function issueToken(User $user, string $tenantId, string $expiresIn = '+90 days'): string
{
    return $user->createTenantToken($tenantId, 'Pixel 8', ['staff'], new DateTimeImmutable($expiresIn), 'device-1')->plainTextToken;
}

it('registers the Identity module implementations of the tenancy contracts', function () {
    expect(app(MembershipResolver::class))->toBeInstanceOf(ActiveMembershipResolver::class)
        ->and(Sanctum::$personalAccessTokenModel)->toBe(PersonalAccessToken::class);
});

it('stores a tenant-scoped token with device and expiry under the morph alias', function () {
    $plain = issueToken($this->user, $this->tenant);
    [$id] = explode('|', $plain, 2);
    $row = Seed::db()->table('personal_access_tokens')->where('id', $id)->first();

    expect(Str::isUuid($id))->toBeTrue()
        ->and($row->tokenable_type)->toBe('user')
        ->and($row->tokenable_id)->toBe($this->userId)
        ->and($row->tenant_id)->toBe($this->tenant)
        ->and($row->device_id)->toBe('device-1')
        ->and($row->expires_at)->not->toBeNull()
        ->and($row->token)->toBe(hash('sha256', explode('|', $plain, 2)[1]));
});

it('refuses tokens without a tenant or an expiry', function () {
    expect(fn () => $this->user->createToken('legacy'))->toThrow(LogicException::class)
        ->and(Seed::sqlState(fn () => Seed::db()->table('personal_access_tokens')->insert([
            'tokenable_type' => 'user', 'tokenable_id' => $this->userId, 'tenant_id' => $this->tenant,
            'name' => 'no expiry', 'token' => hash('sha256', 'x'),
        ])))->toBe('23502');
});

it('authenticates the token and runs the request in the token tenant as its membership', function () {
    $this->withToken(issueToken($this->user, $this->tenant))->getJson('/_test/me')
        ->assertOk()
        ->assertJson([
            'tenant' => $this->tenant,
            'actor' => $this->membership,
            'session' => ['tenant' => $this->tenant, 'level' => 1, 'server_tx' => true],
            'user' => $this->userId,
        ]);

    expect(Seed::db()->table('personal_access_tokens')->value('last_used_at'))->not->toBeNull();
});

// Значення наборів — замикання: Pest викликає їх після beforeEach, прив'язавши до тесту.
it('denies a token of a tenant where the user has no active membership', function (string $tenantId) {
    $this->withToken(issueToken($this->user, $tenantId))->getJson('/_test/me')->assertForbidden();
})->with([
    'no membership in the token tenant' => [fn () => Seed::tenant()],
    'disabled membership' => [function () {
        Seed::db()->table('tenant_memberships')->where('id', $this->membership)->update(['status' => 'disabled']);

        return $this->tenant;
    }],
    'disabled user' => [function () {
        Seed::db()->table('users')->where('id', $this->userId)->update(['disabled_at' => now()]);

        return $this->tenant;
    }],
]);

it('rejects expired, unknown and malformed tokens with 401', function (string $token) {
    $this->withToken($token)->getJson('/_test/me')->assertUnauthorized();
})->with([
    'expired' => [fn () => issueToken($this->user, $this->tenant, '-1 minute')],
    'wrong secret' => [fn () => explode('|', issueToken($this->user, $this->tenant), 2)[0].'|'.Str::random(48)],
    'unknown id' => [fn () => Str::uuid7()->toString().'|'.Str::random(48)],
    'malformed id' => [fn () => 'not-a-uuid|'.Str::random(48)],
    'no id' => [fn () => Str::random(48)],
]);
