<?php

use App\Modules\Clients\Actions\SeedNameVariants;
use App\Modules\Ops\Console\Commands\NamesSeedCommand;
use Tests\Support\Schema\Seed;

/*
 * names:seed (задача 1.2.6, арх. 4.1, 8.5.5): довідник розмовних форм жіночих імен під nails_ops; повтор нічого не
 * змінює, прибрана з файлу форма видаляється.
 */

/**
 * @return array<string, list<string>>
 */
function nameVariantsData(): array
{
    return require base_path(NamesSeedCommand::DATA_FILE);
}

it('keeps the data file valid: normalized names, no form equal to its name, about three hundred names', function () {
    $pairs = SeedNameVariants::pairs(nameVariantsData());
    $names = collect($pairs)->flatten()->unique();

    expect(count(nameVariantsData()))->toBeGreaterThanOrEqual(100)
        ->and($names->count())->toBeGreaterThanOrEqual(300)
        ->and($pairs['олена'."\0".'лена'] ?? null)->toBe(['олена', 'лена'])
        ->and($pairs['олена'."\0".'алена'] ?? null)->toBe(['олена', 'алена'])
        ->and($pairs['олена'."\0".'альона'] ?? null)->toBe(['олена', 'альона'])
        ->and(collect($pairs)->filter(fn (array $pair) => $pair[0] === $pair[1])->all())->toBe([]);
});

it('seeds the name variants and changes nothing on a repeated run', function () {
    $this->artisan('names:seed')->expectsOutputToContain('Довідник імен оновлено')->assertSuccessful();

    $db = Seed::db();
    $total = count(SeedNameVariants::pairs(nameVariantsData()));

    expect($db->table('name_variants')->count())->toBe($total)
        ->and($db->table('name_variants')->where('variant', 'лена')->pluck('canonical')->all())->toBe(['олена'])
        ->and($db->table('name_variants')->where('variant', 'ксюша')->orderBy('canonical')->pluck('canonical')->all())->toBe(['ксенія', 'оксана']);

    $this->artisan('names:seed')->expectsOutputToContain('уже актуальний')->assertSuccessful();

    expect($db->table('name_variants')->count())->toBe($total)
        ->and($db->table('ops_audit_log')->where('command', 'names:seed')->pluck('exit_code')->all())->toBe([0, 0]);
});

it('removes the forms that are no longer in the data file', function () {
    $db = Seed::db();
    $db->table('name_variants')->insert(['canonical' => 'олена', 'variant' => 'стара-форма']);

    $this->artisan('names:seed')->expectsOutputToContain('видалено 1')->assertSuccessful();

    expect($db->table('name_variants')->where('variant', 'стара-форма')->count())->toBe(0);
});
