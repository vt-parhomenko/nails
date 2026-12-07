<?php

use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Послуги тенанта в API майстра (задача 1.2.1, арх. 4.3, 7.4): CRUD, комбо, додаткові, розмовні назви, If-Match,
 * права в студії, ізоляція тенантів, журнал, calendar_version і подія ServicesChanged → purge сторінок.
 */

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);
    $this->owner = MasterApi::member('owner', ['slug' => 'olena-nails']);
    $this->token = MasterApi::token($this->owner['user'], $this->owner['tenant']);
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function serviceApi(object $test, string $method, string $uri, array $body = [], array $headers = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->json($method, $uri, $body, $headers);
}

/**
 * @param  array<string, mixed>  $body
 */
function newServiceId(object $test, array $body = []): string
{
    return serviceApi($test, 'POST', '/api/v1/services', [
        'name' => 'Манікюр',
        'duration_min' => 60,
        'price_amount' => 50000,
        ...$body,
    ])->assertCreated()->json('data.id');
}

function calendarVersion(string $tenantId): int
{
    return (int) Seed::db()->table('tenants')->where('id', $tenantId)->value('calendar_version');
}

/**
 * @return list<string>
 */
function serviceLogOperations(string $tenantId): array
{
    return Seed::db()->table('action_log')->where('tenant_id', $tenantId)->orderBy('id')->pluck('operation')->all();
}

describe('create and read', function () {
    it('creates a main service with every field and returns it in full', function () {
        serviceApi($this, 'POST', '/api/v1/services', [
            'name' => '  Манікюр із покриттям ',
            'description' => "Зняття, манікюр і покриття.\nДизайн окремо.",
            'duration_min' => 90,
            'price_amount' => 65000,
            'price_is_from' => true,
            'buffer_before_min' => 5,
            'buffer_after_min' => 15,
            'is_bookable_online' => false,
            'position' => 7,
        ])
            ->assertCreated()
            ->assertExactJson(['data' => [
                'id' => Seed::db()->table('services')->value('id'),
                'kind' => 'main',
                'name' => 'Манікюр із покриттям',
                'description' => "Зняття, манікюр і покриття.\nДизайн окремо.",
                'catalog_service_id' => null,
                'catalog_category_id' => null,
                'duration_min' => 90,
                'price_amount' => 65000,
                'price_is_from' => true,
                'currency' => 'UAH',
                'buffer_before_min' => 5,
                'buffer_after_min' => 15,
                'is_bookable_online' => false,
                'is_active' => true,
                'position' => 7,
                'combo_item_ids' => [],
                'addon_ids' => [],
                'aliases' => [],
                'version' => 1,
            ]]);

        $log = Seed::db()->table('action_log')->where('tenant_id', $this->owner['tenant'])->sole();
        expect($log)->toMatchObject([
            'actor_type' => 'staff',
            'actor_id' => $this->owner['staff'],
            'user_id' => $this->owner['user'],
            'entity_type' => 'service',
            'operation' => 'service.create',
            'version_after' => 1,
        ])->and(json_decode((string) $log->after, true))->toMatchArray(['name' => 'Манікюр із покриттям', 'duration_min' => 90, 'kind' => 'main']);
    });

    it('lists live services of the tenant by position, including inactive ones', function () {
        $second = newServiceId($this, ['name' => 'Педикюр', 'position' => 2]);
        $first = newServiceId($this, ['name' => 'Манікюр', 'position' => 1, 'is_active' => false]);
        $deleted = newServiceId($this, ['name' => 'Видалена', 'position' => 0]);
        serviceApi($this, 'DELETE', "/api/v1/services/{$deleted}")->assertNoContent();
        Seed::service(Seed::tenant(), 60, ['name' => 'Чужа']);

        serviceApi($this, 'GET', '/api/v1/services')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first)
            ->assertJsonPath('data.0.is_active', false)
            ->assertJsonPath('data.1.id', $second);

        serviceApi($this, 'GET', "/api/v1/services/{$second}")->assertOk()->assertJsonPath('data.name', 'Педикюр');
        serviceApi($this, 'GET', "/api/v1/services/{$deleted}")->assertNotFound()->assertJsonPath('code', 'not_found');
    });

    it('validates the form', function (array $body, array $errors) {
        serviceApi($this, 'POST', '/api/v1/services', array_replace(['name' => 'Манікюр', 'duration_min' => 60, 'price_amount' => 50000], $body))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors($errors);

        expect(Seed::db()->table('services')->count())->toBe(0);
    })->with([
        'no name' => [['name' => ''], ['name']],
        'multi-line name' => [['name' => "Манікюр\nпедикюр"], ['name']],
        'long name' => [['name' => str_repeat('а', 101)], ['name']],
        'control characters in description' => [['description' => "Опис\x07"], ['description']],
        'zero duration of a main service' => [['duration_min' => 0], ['duration_min']],
        'too long' => [['duration_min' => 721], ['duration_min']],
        'negative price' => [['price_amount' => -1], ['price_amount']],
        'fractional price' => [['price_amount' => 100.5], ['price_amount']],
        'unknown kind' => [['kind' => 'bundle'], ['kind']],
        'negative buffer' => [['buffer_after_min' => -5], ['buffer_after_min']],
        'combo items for a main service' => [['combo_item_ids' => [(string) Str::uuid7(), (string) Str::uuid7()]], ['combo_item_ids']],
        'duplicate addons' => [['addon_ids' => ['0193a4e0-0000-7000-8000-000000000001', '0193a4e0-0000-7000-8000-000000000001']], ['addon_ids.1']],
        'too long alias' => [['aliases' => [str_repeat('а', 61)]], ['aliases.0']],
    ]);

    it('allows an addon that adds no time', function () {
        serviceApi($this, 'POST', '/api/v1/services', ['kind' => 'addon', 'name' => 'Дизайн', 'duration_min' => 0, 'price_amount' => 5000])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'addon')
            ->assertJsonPath('data.duration_min', 0);
    });
});

describe('update', function () {
    beforeEach(function () {
        $this->service = newServiceId($this, ['buffer_after_min' => 10]);
        Seed::db()->table('action_log')->delete();
        $this->calendar = calendarVersion($this->owner['tenant']);
    });

    it('changes only the given fields, bumps the version and logs before and after', function () {
        serviceApi($this, 'PATCH', "/api/v1/services/{$this->service}", [
            'price_amount' => 55000,
            'buffer_after_min' => null,
            'description' => '',
            'show_in_catalog' => true,
        ], ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Манікюр')
            ->assertJsonPath('data.price_amount', 55000)
            ->assertJsonPath('data.buffer_after_min', null)
            ->assertJsonPath('data.version', 2);

        $log = Seed::db()->table('action_log')->where('tenant_id', $this->owner['tenant'])->sole();
        expect($log->operation)->toBe('service.update')
            ->and($log->version_after)->toBe(2)
            ->and(json_decode((string) $log->before, true))->toBe(['price_amount' => 50000, 'buffer_after_min' => 10])
            ->and(json_decode((string) $log->after, true))->toBe(['price_amount' => 55000, 'buffer_after_min' => null])
            ->and(calendarVersion($this->owner['tenant']))->toBe($this->calendar + 1);

        Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => $job->urls === [
            'https://example.ua/olena-nails',
            'https://example.ua/olena-nails/book',
            'https://example.ua/olena-nails/tg',
        ]);
    });

    it('writes nothing when nothing changes', function () {
        Queue::fake([PurgeEdgeCache::class]);

        serviceApi($this, 'PATCH', "/api/v1/services/{$this->service}", ['name' => 'Манікюр', 'kind' => 'main'], ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.version', 1);

        expect(serviceLogOperations($this->owner['tenant']))->toBe([])
            ->and(calendarVersion($this->owner['tenant']))->toBe($this->calendar);
        Queue::assertNothingPushed();
    });

    it('requires a current If-Match', function () {
        serviceApi($this, 'PATCH', "/api/v1/services/{$this->service}", ['price_amount' => 1])
            ->assertStatus(428)->assertJsonPath('code', 'precondition_required');

        serviceApi($this, 'PATCH', "/api/v1/services/{$this->service}", ['price_amount' => 1], ['If-Match' => '2'])
            ->assertStatus(412)->assertJsonPath('code', 'version_mismatch');

        expect(Seed::db()->table('services')->where('id', $this->service)->value('price_amount'))->toBe(50000);
    });

    it('keeps the kind and sends compositions to their own endpoints', function (array $body, string $error) {
        serviceApi($this, 'PATCH', "/api/v1/services/{$this->service}", $body, ['If-Match' => '1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$error]);
    })->with([
        'kind' => [['kind' => 'addon'], 'kind'],
        'combo items' => [['combo_item_ids' => []], 'combo_item_ids'],
        'addons' => [['addon_ids' => []], 'addon_ids'],
        'aliases' => [['aliases' => ['манік']], 'aliases'],
        'zero duration' => [['duration_min' => 0], 'duration_min'],
        'empty name' => [['name' => null], 'name'],
    ]);

    it('returns 404 for a missing service and for a path that is not a lowercase uuid', function () {
        serviceApi($this, 'PATCH', '/api/v1/services/'.Str::uuid7(), ['price_amount' => 1], ['If-Match' => '1'])->assertNotFound();
        serviceApi($this, 'PATCH', '/api/v1/services/'.strtoupper($this->service), ['price_amount' => 1], ['If-Match' => '1'])->assertNotFound();
        serviceApi($this, 'GET', '/api/v1/services/manicure')->assertNotFound()->assertJsonPath('code', 'not_found');
    });
});

describe('delete', function () {
    it('soft-deletes the service with its links and keeps appointments pointing at it', function () {
        $addon = newServiceId($this, ['kind' => 'addon', 'name' => 'Гель-лак', 'duration_min' => 30]);
        $main = newServiceId($this, ['addon_ids' => [$addon], 'aliases' => ['манік']]);
        $calendar = calendarVersion($this->owner['tenant']);

        serviceApi($this, 'DELETE', "/api/v1/services/{$addon}")->assertNoContent();
        serviceApi($this, 'DELETE', "/api/v1/services/{$main}")->assertNoContent();

        $db = Seed::db();
        expect($db->table('services')->whereNull('deleted_at')->count())->toBe(0)
            ->and($db->table('services')->count())->toBe(2)
            ->and($db->table('service_addons')->count())->toBe(0)
            ->and($db->table('service_aliases')->count())->toBe(0)
            ->and(calendarVersion($this->owner['tenant']))->toBe($calendar + 2)
            ->and(serviceLogOperations($this->owner['tenant']))->toBe(['service.create', 'service.create', 'service.delete', 'service.delete']);

        $log = $db->table('action_log')->where('entity_id', $main)->where('operation', 'service.delete')->sole();
        expect(json_decode((string) $log->before, true))->toMatchArray(['name' => 'Манікюр', 'aliases' => ['манік'], 'addon_ids' => []]);

        serviceApi($this, 'DELETE', "/api/v1/services/{$main}")->assertNotFound();
    });

    it('refuses to delete an item of a live combo', function () {
        $manicure = newServiceId($this, ['name' => 'Манікюр']);
        $coating = newServiceId($this, ['name' => 'Покриття', 'kind' => 'addon', 'duration_min' => 30]);
        $combo = newServiceId($this, ['name' => 'Манікюр + покриття', 'kind' => 'combo', 'duration_min' => 90, 'combo_item_ids' => [$manicure, $coating]]);

        serviceApi($this, 'DELETE', "/api/v1/services/{$coating}")
            ->assertConflict()
            ->assertJsonPath('code', 'service_in_use')
            ->assertJsonPath('combos', [['id' => $combo, 'name' => 'Манікюр + покриття']])
            ->assertJsonPath('detail', 'Послуга входить до комбо: «Манікюр + покриття». Спершу приберіть її зі складу комбо.');

        // Після видалення комбо складову видалити можна.
        serviceApi($this, 'DELETE', "/api/v1/services/{$combo}")->assertNoContent();
        serviceApi($this, 'DELETE', "/api/v1/services/{$coating}")->assertNoContent();

        expect(Seed::db()->table('service_combo_items')->count())->toBe(0);
    });
});

describe('combos, addons and aliases', function () {
    beforeEach(function () {
        $this->manicure = newServiceId($this, ['name' => 'Манікюр']);
        $this->pedicure = newServiceId($this, ['name' => 'Педикюр']);
        $this->gel = newServiceId($this, ['name' => 'Гель-лак', 'kind' => 'addon', 'duration_min' => 30]);
        $this->design = newServiceId($this, ['name' => 'Дизайн', 'kind' => 'addon', 'duration_min' => 0]);
    });

    it('creates a combo of main and addon services and replaces its items in order', function () {
        $combo = serviceApi($this, 'POST', '/api/v1/services', [
            'kind' => 'combo', 'name' => 'Манікюр + гель-лак', 'duration_min' => 120, 'price_amount' => 80000,
            'combo_item_ids' => [$this->manicure, $this->gel], 'addon_ids' => [$this->design],
        ])
            ->assertCreated()
            ->assertJsonPath('data.combo_item_ids', [$this->manicure, $this->gel])
            ->assertJsonPath('data.addon_ids', [$this->design])
            ->json('data.id');

        serviceApi($this, 'PUT', "/api/v1/services/{$combo}/combo-items", ['combo_item_ids' => [$this->pedicure, $this->manicure, $this->gel]])
            ->assertOk()
            ->assertJsonPath('data.combo_item_ids', [$this->pedicure, $this->manicure, $this->gel])
            ->assertJsonPath('data.duration_min', 120)
            ->assertJsonPath('data.version', 2);

        // Той самий склад — без змін і без нової версії.
        serviceApi($this, 'PUT', "/api/v1/services/{$combo}/combo-items", ['combo_item_ids' => [$this->pedicure, $this->manicure, $this->gel]])
            ->assertOk()->assertJsonPath('data.version', 2);

        $log = Seed::db()->table('action_log')->where('operation', 'service.combo_items')->sole();
        expect(json_decode((string) $log->before, true))->toBe(['combo_item_ids' => [$this->manicure, $this->gel]]);
    });

    it('validates combo items', function (Closure $items, array $errors) {
        serviceApi($this, 'POST', '/api/v1/services', [
            'kind' => 'combo', 'name' => 'Комбо', 'duration_min' => 120, 'price_amount' => 1, 'combo_item_ids' => $items($this),
        ])->assertUnprocessable()->assertJsonValidationErrors($errors);
    })->with([
        'one item' => [fn ($t) => [$t->manicure], ['combo_item_ids']],
        'no items' => [fn () => [], ['combo_item_ids']],
        'unknown item' => [fn ($t) => [$t->manicure, (string) Str::uuid7()], ['combo_item_ids.1']],
        'item of another tenant' => [fn ($t) => [Seed::service(Seed::tenant()), $t->manicure], ['combo_item_ids.0']],
    ]);

    it('does not nest combos and keeps items to combos only', function () {
        $combo = newServiceId($this, ['kind' => 'combo', 'name' => 'Комбо', 'duration_min' => 120, 'combo_item_ids' => [$this->manicure, $this->pedicure]]);

        serviceApi($this, 'PUT', "/api/v1/services/{$combo}/combo-items", ['combo_item_ids' => [$this->manicure, $combo]])
            ->assertUnprocessable()->assertJsonValidationErrors(['combo_item_ids.1']);
        serviceApi($this, 'POST', '/api/v1/services', [
            'kind' => 'combo', 'name' => 'Комбо 2', 'duration_min' => 120, 'price_amount' => 1, 'combo_item_ids' => [$this->manicure, $combo],
        ])->assertUnprocessable()->assertJsonValidationErrors(['combo_item_ids.1']);
        serviceApi($this, 'PUT', "/api/v1/services/{$this->manicure}/combo-items", ['combo_item_ids' => [$this->pedicure, $this->gel]])
            ->assertUnprocessable()->assertJsonValidationErrors(['combo_item_ids']);
    });

    it('offers only addons to main services and combos', function () {
        serviceApi($this, 'PUT', "/api/v1/services/{$this->manicure}/addons", ['addon_ids' => [$this->design, $this->gel]])
            ->assertOk()
            ->assertJsonPath('data.addon_ids', [$this->design, $this->gel]);

        serviceApi($this, 'PUT', "/api/v1/services/{$this->manicure}/addons", ['addon_ids' => [$this->pedicure]])
            ->assertUnprocessable()->assertJsonValidationErrors(['addon_ids.0']);
        serviceApi($this, 'PUT', "/api/v1/services/{$this->gel}/addons", ['addon_ids' => [$this->design]])
            ->assertUnprocessable()->assertJsonValidationErrors(['addon_ids']);

        serviceApi($this, 'PUT', "/api/v1/services/{$this->manicure}/addons", ['addon_ids' => []])
            ->assertOk()->assertJsonPath('data.addon_ids', []);
        serviceApi($this, 'PUT', "/api/v1/services/{$this->manicure}/addons", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['addon_ids']);
    });

    it('normalizes aliases, keeps the source of the ones that stay and does not touch the calendar version', function () {
        $calendar = calendarVersion($this->owner['tenant']);
        Seed::db()->table('service_aliases')->insert([
            'tenant_id' => $this->owner['tenant'], 'service_id' => $this->manicure, 'alias_normalized' => 'нігті', 'source' => 'staff_choice',
        ]);

        serviceApi($this, 'PUT', "/api/v1/services/{$this->manicure}/aliases", ['aliases' => ['  Манік ', 'манік', 'Нігті', 'пʼятка   ногтів']])
            ->assertOk()
            ->assertJsonPath('data.aliases', ['манік', 'нігті', "п'ятка ногтів"])
            ->assertJsonPath('data.version', 2);

        expect(Seed::db()->table('service_aliases')->orderBy('alias_normalized')->pluck('source', 'alias_normalized')->all())
            ->toBe(['манік' => 'manual', 'нігті' => 'staff_choice', "п'ятка ногтів" => 'manual'])
            ->and(calendarVersion($this->owner['tenant']))->toBe($calendar);

        serviceApi($this, 'PUT', "/api/v1/services/{$this->manicure}/aliases", ['aliases' => []])->assertOk()->assertJsonPath('data.aliases', []);
    });
});

describe('roles and tenants', function () {
    it('lets a studio master read services but not change them', function () {
        $service = newServiceId($this);
        $master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Ірина');
        $token = MasterApi::token($master['user'], $master['tenant']);

        serviceApi($this, 'GET', '/api/v1/services', token: $token)->assertOk()->assertJsonCount(1, 'data');
        serviceApi($this, 'GET', "/api/v1/services/{$service}", token: $token)->assertOk();

        foreach ([
            ['POST', '/api/v1/services', ['name' => 'Х', 'duration_min' => 60, 'price_amount' => 1], []],
            ['PATCH', "/api/v1/services/{$service}", ['price_amount' => 1], ['If-Match' => '1']],
            ['DELETE', "/api/v1/services/{$service}", [], []],
            ['PUT', "/api/v1/services/{$service}/addons", ['addon_ids' => []], []],
            ['PUT', "/api/v1/services/{$service}/aliases", ['aliases' => []], []],
        ] as [$method, $uri, $body, $headers]) {
            serviceApi($this, $method, $uri, $body, $headers, $token)->assertForbidden()->assertJsonPath('code', 'forbidden');
        }

        expect(Seed::db()->table('services')->whereNull('deleted_at')->count())->toBe(1);
    });

    it('never reads or changes the services of another tenant', function () {
        $other = MasterApi::member('owner');
        $foreign = Seed::service($other['tenant'], 60, ['name' => 'Чужа послуга']);

        serviceApi($this, 'GET', '/api/v1/services')->assertOk()->assertJsonCount(0, 'data');

        foreach ([
            ['GET', "/api/v1/services/{$foreign}", [], []],
            ['PATCH', "/api/v1/services/{$foreign}", ['price_amount' => 1], ['If-Match' => '1']],
            ['DELETE', "/api/v1/services/{$foreign}", [], []],
            ['PUT', "/api/v1/services/{$foreign}/aliases", ['aliases' => ['х']], []],
        ] as [$method, $uri, $body, $headers]) {
            serviceApi($this, $method, $uri, $body, $headers)->assertNotFound();
        }

        expect(Seed::db()->table('services')->where('id', $foreign)->first())
            ->price_amount->toBe(50000)
            ->deleted_at->toBeNull();
    });

    it('rolls back a failed change without a purge', function () {
        Queue::fake([PurgeEdgeCache::class]);

        serviceApi($this, 'POST', '/api/v1/services', ['name' => 'Комбо', 'kind' => 'combo', 'duration_min' => 60, 'price_amount' => 1, 'combo_item_ids' => [(string) Str::uuid7(), (string) Str::uuid7()]])
            ->assertUnprocessable();

        Queue::assertNothingPushed();
        expect(Seed::db()->table('services')->count())->toBe(0)
            ->and(serviceLogOperations($this->owner['tenant']))->toBe([]);
    });
});
