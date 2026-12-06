<?php

use App\Platform\Tenancy\Actor;
use App\Platform\Tenancy\ActorType;
use App\Platform\Tenancy\Exceptions\MissingTenantContext;
use App\Platform\Tenancy\Exceptions\TenantMismatch;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;

const TENANT_A = '0190a0b2-7c3d-7e4f-8a5b-6c7d8e9f0a1b';
const TENANT_B = '0190a0b2-7c3d-7e4f-8a5b-6c7d8e9f0a1c';

it('starts empty and refuses to hand out a missing tenant', function () {
    $context = new TenantContext;

    expect($context->tenantId())->toBeNull()
        ->and($context->hasTenant())->toBeFalse()
        ->and(fn () => $context->requireTenantId())->toThrow(MissingTenantContext::class);
});

it('binds one tenant and refuses to switch without clearing', function () {
    $context = new TenantContext;
    $context->set(TENANT_A, Actor::membership('m-1'));
    $context->set(TENANT_A);

    expect($context->requireTenantId())->toBe(TENANT_A)
        ->and($context->actor())->toEqual(Actor::membership('m-1'))
        ->and(fn () => $context->set(TENANT_B))->toThrow(TenantMismatch::class);

    $context->clear();
    $context->set(TENANT_B);

    expect($context->tenantId())->toBe(TENANT_B);
});

it('accepts only canonical lowercase UUIDs', function (mixed $id, bool $valid) {
    expect(TenantContext::isValidId($id))->toBe($valid);
})->with([
    'canonical' => [TENANT_A, true],
    'uppercase' => [strtoupper(TENANT_A), false],
    'no dashes' => [str_replace('-', '', TENANT_A), false],
    'empty' => ['', false],
    'null' => [null, false],
    'trailing newline' => [TENANT_A."\n", false],
]);

it('scopes a tenant for a callback and clears it even after an exception', function () {
    $context = new TenantContext;

    $seen = $context->scope(TENANT_A, fn () => [$context->tenantId(), $context->actor()]);

    expect($seen)->toBe([TENANT_A, null])
        ->and($context->tenantId())->toBeNull();

    expect(fn () => $context->within(TENANT_A, fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class);
    expect($context->tenantId())->toBeNull();
});

it('uses the system actor for system code and keeps an outer context', function () {
    $context = new TenantContext;

    expect($context->within(TENANT_A, fn () => $context->actor()?->type))->toBe(ActorType::System);

    $context->set(TENANT_A, Actor::membership('m-1'));
    $context->within(TENANT_A, fn () => null);

    expect($context->tenantId())->toBe(TENANT_A)
        ->and($context->actor()?->id)->toBe('m-1')
        ->and(fn () => $context->within(TENANT_B, fn () => null))->toThrow(TenantMismatch::class);
});

it('is scoped in the container together with TenantDb', function () {
    $context = app(TenantContext::class);

    expect(app(TenantContext::class))->toBe($context)
        ->and(app(TenantDb::class))->toBe(app(TenantDb::class));

    $db = app(TenantDb::class);
    app()->forgetScopedInstances();

    expect(app(TenantContext::class))->not->toBe($context)
        ->and(app(TenantDb::class))->not->toBe($db);
});
