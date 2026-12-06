<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * TLS завершується на Cloudflare: схема й IP клієнта приходять заголовками (арх. 14.1, 14.2).
 */

beforeEach(function () {
    Route::get('/_test/request-info', fn (Request $request) => [
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'host' => $request->getHost(),
    ]);
});

it('trusts the forwarded scheme and client address', function () {
    $this->getJson('/_test/request-info', [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-For' => '203.0.113.7',
    ])->assertExactJson([
        'secure' => true,
        'ip' => '203.0.113.7',
        'host' => 'localhost',
    ]);
});

it('ignores the forwarded host', function () {
    $this->getJson('/_test/request-info', ['X-Forwarded-Host' => 'evil.example'])
        ->assertJsonPath('host', 'localhost');
});
