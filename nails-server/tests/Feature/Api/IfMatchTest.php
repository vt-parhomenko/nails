<?php

use App\Platform\Http\Middleware\RequireIfMatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * if.match (задача 1.2.7, арх. 7.1): PATCH вимагає If-Match з версією ресурсу; без неї — 428 precondition_required.
 * Порівняння з поточною версією (412 version_mismatch) — у Action, тести — разом із маршрутами (TenantProfileTest).
 */

beforeEach(function () {
    Route::middleware(['api', 'if.match'])
        ->patch('/api/v1/_probe/versioned', fn (Request $request) => response()->json(['version' => RequireIfMatch::version($request)]));
});

it('passes the version from If-Match in plain and ETag forms', function (string $header, int $version) {
    $this->patchJson('/api/v1/_probe/versioned', [], ['If-Match' => $header])
        ->assertOk()
        ->assertExactJson(['version' => $version]);
})->with([
    'plain' => ['7', 7],
    'quoted' => ['"7"', 7],
    'weak' => ['W/"12"', 12],
    'padded' => [' 3 ', 3],
]);

it('answers 428 without a usable version', function (?string $header) {
    $headers = $header === null ? [] : ['If-Match' => $header];

    $this->patchJson('/api/v1/_probe/versioned', [], $headers)
        ->assertStatus(428)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson([
            'status' => 428,
            'code' => 'precondition_required',
            'title' => 'Потрібна версія ресурсу.',
            'detail' => 'Додайте заголовок If-Match з версією ресурсу (поле version останньої відповіді).',
        ]);
})->with([
    'missing' => null,
    'any' => '*',
    'not a number' => 'abc',
    'list' => '"1", "2"',
    'negative' => '-1',
    'too long' => '12345678901',
]);
