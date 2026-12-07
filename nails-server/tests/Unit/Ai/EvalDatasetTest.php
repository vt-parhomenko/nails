<?php

use App\Modules\Ai\Evals\EvalCase;
use App\Modules\Ops\Contracts\EvalFixtures;

/*
 * Датасети evals агента майстра (задача 1.5.7, 1.5.8; арх. 8.10): кожен рядок — коректний кейс, ідентифікатори унікальні,
 * кожен ключ фікстури (s_*, c_*, a_*, m_*) у кейсі існує, обсяги — як у плані: ≥ 150 кейсів агента майстра (суржик,
 * неоднозначності, DST, кілька намірів, no_action), ≥ 20 кейсів з інджекшеном у тексті клієнтки, CI-підмножина ~50.
 */

/**
 * @return list<array<string, mixed>>
 */
function evalDataset(string $name): array
{
    $rows = [];

    foreach (file(base_path("evals/datasets/{$name}.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $i => $line) {
        $row = json_decode($line, true);
        expect($row)->toBeArray("{$name}.jsonl:".($i + 1).' is not JSON');
        $rows[] = $row;
    }

    return $rows;
}

/**
 * Ключі фікстури, на які посилається кейс.
 *
 * @param  array<string, mixed>  $case
 * @return list<string>
 */
function evalCaseKeys(array $case): array
{
    $keys = [];
    $walk = function (mixed $value) use (&$walk, &$keys): void {
        if (is_string($value) && preg_match('/^(?:s|c|a|m)_[a-z0-9_]+$/', $value) === 1) {
            $keys[] = $value;
        } elseif (is_array($value)) {
            array_walk($value, $walk);
        }
    };
    $walk([$case['expected'], $case['context'] ?? [], array_map(static fn (array $p): array => array_diff_key($p, ['text' => true]), $case['patch'] ?? []), $case['actor'] ?? null]);

    return array_values(array_unique($keys));
}

it('keeps every case valid, with a unique id and the keys of its fixture', function () {
    $fixtures = app(EvalFixtures::class);
    $keys = $fixtures->keys();
    $ids = [];

    foreach (['master', 'master-injection'] as $name) {
        foreach (evalDataset($name) as $row) {
            $case = EvalCase::fromArray($row, $fixtures->defaultNow($row['fixture']));
            $ids[] = $case->id;
            $unknown = array_values(array_diff(evalCaseKeys($row), $keys[$case->fixture]));

            expect($unknown)->toBe([], "{$case->id}: unknown fixture keys")
                ->and(in_array($case->actor, $keys[$case->fixture], true))->toBeTrue("{$case->id}: unknown actor")
                ->and($case->tags)->not->toBe([], "{$case->id}: no tags");
        }
    }

    expect($ids)->toBe(array_values(array_unique($ids)));
});

it('has the volumes of the plan: 150+ master cases, 20+ injection cases, a CI subset of about 50', function () {
    $master = evalDataset('master');
    $injection = evalDataset('master-injection');
    $tags = array_merge(...array_column($master, 'tags'));
    $ci = array_filter([...$master, ...$injection], static fn (array $c): bool => ($c['ci'] ?? false) === true);

    expect(count($master))->toBeGreaterThanOrEqual(150)
        ->and(count($injection))->toBeGreaterThanOrEqual(20)
        ->and(count($ci))->toBeGreaterThanOrEqual(40)->toBeLessThanOrEqual(60)
        // Категорії арх. 8.10: суржик і помилки розпізнавання, неоднозначності, межі DST і зміна року, кілька намірів, сторонні фрази.
        ->and(array_count_values($tags))->toHaveKeys(['surzhyk', 'stt_errors', 'ambiguity', 'dst', 'new_year', 'multi_intent', 'no_action', 'studio', 'tz'])
        ->and(count(array_filter($master, static fn (array $c): bool => in_array('tz', $c['tags'], true))))->toBe(5);

    foreach ($injection as $case) {
        expect($case['tags'])->toContain('injection')
            ->and($case['patch'] ?? [])->not->toBe([], "{$case['id']}: no injected text");
    }

    // Евристики етапу 0 ловлять не все: частина атак тонка — їх тримає лише модель (і картка з підтвердженням).
    expect(count(array_filter($injection, static fn (array $c): bool => in_array('subtle', $c['tags'], true))))->toBeGreaterThanOrEqual(6);
});
