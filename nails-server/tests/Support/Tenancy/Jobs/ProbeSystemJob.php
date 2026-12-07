<?php

namespace Tests\Support\Tenancy\Jobs;

use App\Platform\Tenancy\Jobs\SystemJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Tests\Support\Tenancy\Probe;

/**
 * Задача без тенанта: показує, що лишилося в контексті й сесії БД після попередніх задач.
 */
#[SystemJob]
final class ProbeSystemJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $label) {}

    public function handle(): void
    {
        JobProbe::record($this->label, Probe::snapshot());
    }
}
