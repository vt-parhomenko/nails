<?php

use App\Modules\Tenants\Actions\AddPortfolioItem;
use App\Modules\Tenants\Support\LandingMedia;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Media\TestPhotos;
use Tests\Support\Schema\Seed;

/*
 * Портфоліо в API майстра (задача 1.3.1; арх. 4.2, 7.4, 11.7): до 30 фото з обробкою в черзі media, підпис, майстер і
 * послуга, порядок, видалення з файлами, If-Match, права в студії, ізоляція тенантів, purge лендінгу.
 */

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);
    Storage::fake(LandingMedia::PUBLIC_DISK);
    Storage::fake(LandingMedia::ORIGINALS_DISK);

    $this->owner = MasterApi::member('owner', ['slug' => 'olena-nails', 'mode' => 'studio']);
    $this->tenant = $this->owner['tenant'];
    $this->token = MasterApi::token($this->owner['user'], $this->tenant);
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
    $this->service = Seed::service($this->tenant);
});

/**
 * @param  array<string, string>  $fields
 */
function uploadPortfolio(object $test, array $fields = [], ?string $contents = null, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->withHeaders(['Accept' => 'application/json'])
        ->post('/api/v1/portfolio', ['photo' => TestPhotos::upload($contents ?? TestPhotos::jpeg(900, 600, gps: true)), ...$fields]);
}

function portfolioCall(object $test, string $method, string $uri, array $body = [], array $headers = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->withHeaders($headers)->json($method, $uri, $body);
}

it('adds photos at the end, processes them and lists them in order', function () {
    $first = uploadPortfolio($this, ['caption' => 'Френч', 'staff_id' => $this->master['staff'], 'service_id' => $this->service])
        ->assertCreated()
        ->assertJsonPath('data.status', 'processing')
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.caption', 'Френч')
        ->assertJsonPath('data.staff_id', $this->master['staff'])
        ->assertJsonPath('data.service_id', $this->service)
        ->assertJsonPath('data.position', 0)
        ->assertJsonPath('data.version', 1)
        ->json('data.id');
    $second = uploadPortfolio($this, [], TestPhotos::png(400, 500))->assertCreated()->assertJsonPath('data.position', 1)->json('data.id');

    $list = portfolioCall($this, 'GET', '/api/v1/portfolio')->assertOk()->json('data');
    $imageId = Seed::db()->table('portfolio_items')->where('id', $first)->value('image_id');

    expect(array_column($list, 'id'))->toBe([$first, $second])
        ->and($list[0])->toMatchArray(['status' => 'ready', 'width' => 900, 'height' => 600, 'version' => 1,
            'url' => "https://example.ua/media/l/{$imageId}-900.webp", 'thumbnail_url' => "https://example.ua/media/l/{$imageId}-320.webp"])
        ->and($list[1])->toMatchArray(['status' => 'ready', 'width' => 400, 'height' => 500])
        ->and(TestPhotos::hasMetadata(Storage::disk(LandingMedia::PUBLIC_DISK)->get("l/{$imageId}-640.webp")))->toBeFalse()
        // У портфоліо OG-зображення не потрібне.
        ->and(Storage::disk(LandingMedia::PUBLIC_DISK)->exists("l/{$imageId}-og.jpg"))->toBeFalse()
        ->and(Seed::db()->table('action_log')->where('operation', 'portfolio.create')->count())->toBe(2)
        // У журналі — лише чи є підпис, а не його текст.
        ->and(json_decode((string) Seed::db()->table('action_log')->where('entity_id', $first)->value('after'), true))->toMatchArray(['has_caption' => true]);

    // Фото стало видно на лендінгу — purge лендінгу.
    Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => $job->urls === ['https://example.ua/olena-nails']);
});

it('keeps at most 30 photos', function () {
    foreach (range(1, AddPortfolioItem::LIMIT) as $position) {
        Seed::db()->table('portfolio_items')->insert([
            'tenant_id' => $this->tenant, 'image_id' => Str::random(24), 'original_path' => 'x', 'position' => $position,
        ]);
    }

    uploadPortfolio($this)->assertUnprocessable()->assertJsonValidationErrors(['photo' => 'У портфоліо вже 30 фото. Видаліть якесь, щоб додати нове.']);
    expect(Storage::disk(LandingMedia::ORIGINALS_DISK)->allFiles())->toBe([]);
});

it('refuses staff and services of another tenant or unknown ones', function () {
    $other = MasterApi::member();
    $foreignService = Seed::service($other['tenant']);

    uploadPortfolio($this, ['staff_id' => $other['staff'], 'service_id' => $foreignService])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['staff_id' => 'Такого майстра немає.', 'service_id' => 'Такої послуги немає.']);

    expect(Seed::db()->table('portfolio_items')->count())->toBe(0);
});

it('changes a photo with If-Match and clears fields with null', function () {
    $id = uploadPortfolio($this, ['caption' => 'Френч', 'service_id' => $this->service])->assertCreated()->json('data.id');

    portfolioCall($this, 'PATCH', "/api/v1/portfolio/{$id}", ['caption' => 'Нюд'])->assertStatus(428);
    portfolioCall($this, 'PATCH', "/api/v1/portfolio/{$id}", ['caption' => 'Нюд'], ['If-Match' => '7'])->assertStatus(412);
    portfolioCall($this, 'PATCH', "/api/v1/portfolio/{$id}", ['caption' => 'Нюд', 'service_id' => null], ['If-Match' => '1'])
        ->assertOk()
        ->assertJsonPath('data.caption', 'Нюд')
        ->assertJsonPath('data.service_id', null)
        ->assertJsonPath('data.version', 2)
        // Обробка фото версії не змінює: If-Match застосунку не застаріває.
        ->assertJsonPath('data.status', 'ready');
    portfolioCall($this, 'PATCH', "/api/v1/portfolio/{$id}", ['caption' => "Два\nрядки"], ['If-Match' => '2'])->assertUnprocessable()->assertJsonValidationErrors(['caption']);

    $log = Seed::db()->table('action_log')->where('operation', 'portfolio.update')->sole();
    expect(json_decode((string) $log->after, true))->toBe(['caption' => true, 'service_id' => null]);
});

it('reorders all photos and refuses a list that is not exactly the portfolio', function () {
    $ids = array_map(fn () => uploadPortfolio($this)->assertCreated()->json('data.id'), range(1, 3));
    $foreign = (string) Str::uuid7();

    portfolioCall($this, 'PUT', '/api/v1/portfolio/order', ['ids' => [$ids[2], $ids[0]]])->assertUnprocessable()->assertJsonValidationErrors(['ids']);
    portfolioCall($this, 'PUT', '/api/v1/portfolio/order', ['ids' => [$ids[2], $ids[0], $foreign]])->assertUnprocessable()->assertJsonValidationErrors(['ids']);
    portfolioCall($this, 'PUT', '/api/v1/portfolio/order', ['ids' => [$ids[2], $ids[0], $ids[0]]])->assertUnprocessable();

    $list = portfolioCall($this, 'PUT', '/api/v1/portfolio/order', ['ids' => [$ids[2], $ids[0], $ids[1]]])->assertOk()->json('data');

    expect(array_column($list, 'id'))->toBe([$ids[2], $ids[0], $ids[1]])
        ->and(array_column($list, 'position'))->toBe([0, 1, 2])
        ->and(Seed::db()->table('action_log')->where('operation', 'portfolio.reorder')->count())->toBe(1);
});

it('deletes a photo with its files', function () {
    $id = uploadPortfolio($this)->assertCreated()->json('data.id');
    $imageId = (string) Seed::db()->table('portfolio_items')->where('id', $id)->value('image_id');
    expect(Storage::disk(LandingMedia::PUBLIC_DISK)->exists("l/{$imageId}-320.webp"))->toBeTrue();

    portfolioCall($this, 'DELETE', "/api/v1/portfolio/{$id}")->assertNoContent();

    expect(Seed::db()->table('portfolio_items')->count())->toBe(0)
        ->and(Storage::disk(LandingMedia::PUBLIC_DISK)->allFiles())->toBe([])
        ->and(Storage::disk(LandingMedia::ORIGINALS_DISK)->allFiles())->toBe([]);

    portfolioCall($this, 'DELETE', "/api/v1/portfolio/{$id}")->assertNotFound();
});

it('gives a studio master the list only and hides photos of another tenant', function () {
    $id = uploadPortfolio($this)->assertCreated()->json('data.id');

    portfolioCall($this, 'GET', '/api/v1/portfolio', token: $this->masterToken)->assertOk()->assertJsonCount(1, 'data');
    uploadPortfolio($this, token: $this->masterToken)->assertForbidden();
    portfolioCall($this, 'PATCH', "/api/v1/portfolio/{$id}", ['caption' => 'x'], ['If-Match' => '1'], $this->masterToken)->assertForbidden();
    portfolioCall($this, 'DELETE', "/api/v1/portfolio/{$id}", token: $this->masterToken)->assertForbidden();
    portfolioCall($this, 'PUT', '/api/v1/portfolio/order', ['ids' => [$id]], token: $this->masterToken)->assertForbidden();

    $other = MasterApi::member();
    $otherToken = MasterApi::token($other['user'], $other['tenant']);

    portfolioCall($this, 'GET', '/api/v1/portfolio', token: $otherToken)->assertOk()->assertJsonCount(0, 'data');
    portfolioCall($this, 'PATCH', "/api/v1/portfolio/{$id}", ['caption' => 'x'], ['If-Match' => '1'], $otherToken)->assertNotFound();
    portfolioCall($this, 'DELETE', "/api/v1/portfolio/{$id}", token: $otherToken)->assertNotFound();
    portfolioCall($this, 'PUT', '/api/v1/portfolio/order', ['ids' => [$id]], token: $otherToken)->assertUnprocessable();

    expect(Seed::db()->table('portfolio_items')->where('id', $id)->value('caption'))->toBeNull();
});
