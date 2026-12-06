<?php

use App\Modules\Ai\Jobs\FinalizeEstimatedUsage;
use App\Modules\Ai\Jobs\FinalizeGenerationCost;

/*
 * Таймаути й спроби AI-черг (задача 1.5.2, арх. 8.2, 9.4): межі ходу ролей вміщаються в timeout supervisor-ів Horizon,
 * а ті — у retry_after з'єднання redis-long; хід агента майстра — одна спроба.
 */

it('fits the master turn and both STT attempts into the ai-master supervisor', function () {
    $supervisor = config('horizon.defaults.ai-master');
    $sttWorst = config('ai.stt.timeout') * count(config('ai.stt.models'));

    expect($supervisor['tries'])->toBe(1)
        ->and(config('ai.roles.master_agent.run_timeout'))->toBe(45)
        ->and(config('ai.roles.master_agent.step_timeout'))->toBe(25)
        ->and($supervisor['timeout'])->toBe(70)
        ->and(config('ai.roles.master_agent.run_timeout'))->toBeLessThan($supervisor['timeout'])
        ->and(config('ai.roles.master_agent_escalation.run_timeout'))->toBeLessThan($supervisor['timeout'])
        ->and($sttWorst)->toBe(30)
        ->and($sttWorst)->toBeLessThan($supervisor['timeout'])
        ->and($supervisor['timeout'])->toBeLessThan(config('queue.connections.redis-long.retry_after'));
});

it('fits the client agent and both guard stages into the ai-bg supervisor', function () {
    $timeout = config('horizon.defaults.ai-bg.timeout');

    expect(config('ai.roles.client_agent.run_timeout'))->toBe(40)
        ->and(config('ai.roles.guard_s1.step_timeout'))->toBe(8)
        ->and(config('ai.roles.guard_s2.step_timeout'))->toBe(20)
        ->and(config('ai.roles.client_agent.run_timeout'))->toBeLessThan($timeout)
        ->and(config('ai.roles.guard_s1.run_timeout') + config('ai.roles.guard_s2.run_timeout'))->toBeLessThan($timeout);
});

it('keeps the HTTP connect timeout and the cost finalization on the low supervisor', function () {
    expect(config('ai.http.connect_timeout'))->toBe(5)
        ->and(config('horizon.defaults.low.queue'))->toContain('ai-maint')
        ->and((new FinalizeGenerationCost('t', 'gen-1'))->queue)->toBe('ai-maint')
        ->and((new FinalizeEstimatedUsage('t', '2026-12-15T00:00:00+00:00'))->queue)->toBe('ai-maint');
});
