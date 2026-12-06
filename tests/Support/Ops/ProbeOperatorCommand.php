<?php

namespace Tests\Support\Ops;

use App\Modules\Ops\Console\OperatorCommand;
use RuntimeException;

/**
 * Тестова команда оператора: виконується, падає з винятком або повертає заданий код.
 */
final class ProbeOperatorCommand extends OperatorCommand
{
    public bool $ran = false;

    protected $signature = 'ops:probe {phone?} {--explode} {--exit=0} {--secret=}';

    protected array $maskedPhoneInputs = ['phone'];

    public function handle(): int
    {
        $this->ran = true;

        if ($this->option('explode')) {
            throw new RuntimeException('Probe failure.');
        }

        return (int) $this->option('exit');
    }
}
