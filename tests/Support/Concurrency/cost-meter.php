<?php

/*
 * Воркер платних викликів для тесту гонки CostMeter (задача 1.5.1, арх. 8.9): окремий процес PHP з власним
 * застосунком і з'єднаннями, як окремий процес черги AI. Чекає на бар'єр (advisory-lock, який тримає тест), далі
 * поспіль робить CostMeter::meter() зі штучним викликом (пауза між перевіркою й фактом), доки ліміт не відмовить.
 *
 *   php tests/Support/Concurrency/cost-meter.php '<json: {tenant, worker, barrier, kind, estimate, cost, pause_ms, max_calls}>'
 *
 * Друкує JSON {passed, refused}.
 */

use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\MeteredCall;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';

/** @var array{tenant: string, worker: int, barrier: int, kind: string, estimate: int, cost: int, pause_ms: int, max_calls: int} $input */
$input = json_decode($argv[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR);

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Бар'єр: усі воркери стартують разом, коли тест відпустить свій ексклюзивний lock.
DB::connection('pgsql')->select('select pg_advisory_lock_shared(?)', [$input['barrier']]);
DB::connection('pgsql')->select('select pg_advisory_unlock_shared(?)', [$input['barrier']]);

$meter = $app->make(CostMeter::class);
$kind = UsageKind::from($input['kind']);
$passed = 0;
$refused = false;

for ($call = 1; $call <= $input['max_calls']; $call++) {
    try {
        $meter->meter($input['tenant'], new UsageCharge($kind, UsagePurpose::MasterAgent, $input['estimate']), function () use ($input, $kind, $call): MeteredCall {
            usleep($input['pause_ms'] * 1000);

            return new MeteredCall(null, [new UsageRecord(
                tenantId: $input['tenant'],
                kind: $kind,
                purpose: UsagePurpose::MasterAgent,
                provider: 'openrouter',
                externalId: "race-{$input['worker']}-{$call}",
                costMicros: $input['cost'],
            )]);
        });
        $passed++;
    } catch (InsufficientCredits|DailyAiLimitExceeded) {
        $refused = true;

        break;
    }
}

echo json_encode(['passed' => $passed, 'refused' => $refused], JSON_THROW_ON_ERROR);
