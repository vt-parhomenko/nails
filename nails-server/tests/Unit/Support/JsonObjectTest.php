<?php

use App\Platform\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;

/*
 * Каст jsonb-об'єкта: порожній масив записується як {}, а не [] (CHECK jsonb_typeof = 'object').
 */

beforeEach(function () {
    $this->cast = new JsonObject;
    $this->model = new class extends Model {};
});

it('always writes a JSON object at the top level', function (mixed $value, string $json) {
    expect($this->cast->set($this->model, 'contacts', $value, []))->toBe($json);
})->with([
    'empty array' => [[], '{}'],
    'associative' => [['instagram_username' => 'olena.nails'], '{"instagram_username":"olena.nails"}'],
    'nested list stays a list' => [['tags' => ['a', 'b']], '{"tags":["a","b"]}'],
    'object' => [(object) ['viber_url' => 'viber://chat?number=%2B380671234567'], '{"viber_url":"viber://chat?number=%2B380671234567"}'],
    'unicode' => [['note' => 'Київ'], '{"note":"Київ"}'],
]);

it('reads a JSON object as an associative array', function () {
    expect($this->cast->get($this->model, 'contacts', '{}', []))->toBe([])
        ->and($this->cast->get($this->model, 'contacts', '{"a":1}', []))->toBe(['a' => 1])
        ->and($this->cast->get($this->model, 'contacts', null, []))->toBeNull();
});

it('refuses lists and scalars', function () {
    expect(fn () => $this->cast->set($this->model, 'contacts', ['a', 'b'], []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->cast->set($this->model, 'contacts', 'text', []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->cast->get($this->model, 'contacts', '[1,2]', []))->toThrow(UnexpectedValueException::class);
});
