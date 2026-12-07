<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Ops\ProbeOperatorCommand;
use Tests\Support\Schema\Seed;

/*
 * Журнал консолі оператора (арх. 14.7): запис до виконання команди, закриття кодом завершення після неї —
 * і тоді, коли команда впала. Без журналу команда не виконується.
 */

function probeCommand(): ProbeOperatorCommand
{
    $command = new ProbeOperatorCommand;
    app(Kernel::class)->registerCommand($command);

    return $command;
}

it('closes the entry with the exit code of the command', function () {
    probeCommand();

    $this->artisan('ops:probe', ['--exit' => 3])->assertExitCode(3);

    $entry = Seed::db()->table('ops_audit_log')->first();

    expect([$entry->command, $entry->exit_code, $entry->operator])->toBe(['ops:probe', 3, 'test-operator'])
        ->and($entry->finished_at)->not->toBeNull()
        ->and(json_decode($entry->args, true))->toEqual(['phone' => null, '--explode' => false, '--exit' => 3, '--secret' => null]);
});

it('keeps the entry and records a failure when the command throws', function () {
    $command = probeCommand();

    expect(fn () => $this->artisan('ops:probe', ['phone' => '0671234567', '--explode' => true])->run())
        ->toThrow(RuntimeException::class, 'Probe failure.');

    $entry = Seed::db()->table('ops_audit_log')->first();

    expect($command->ran)->toBeTrue()
        ->and($entry->exit_code)->toBe(1)
        ->and(json_decode($entry->args, true)['phone'])->toBe('+380*****4567');
});

it('does not run the command when the audit entry cannot be written', function () {
    $command = probeCommand();

    config(['database.connections.pgsql_ops.password' => 'wrong-password']);
    DB::purge('pgsql_ops');

    expect(fn () => $this->artisan('ops:probe')->run())->toThrow(QueryException::class)
        ->and($command->ran)->toBeFalse()
        ->and(Seed::db()->table('ops_audit_log')->count())->toBe(0);
});
