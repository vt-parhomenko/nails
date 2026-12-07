<?php

use Symfony\Component\Process\Process;

/*
 * Без CHANNEL_SECRETS_KEY застосунок не стартує з зрозумілою помилкою (арх. 13.2.1, критерій задачі 2.1.1): окремий
 * процес PHP піднімає застосунок так, як його піднімає HTTP-воркер (не консоль), без ключа — і падає з назвою змінної
 * та порадою, як згенерувати ключ. Консольні команди збірки (package:discover, about) ключа не потребують.
 */

/**
 * @param  array<string, string>  $env
 */
function bootApplication(array $env): Process
{
    $process = new Process([PHP_BINARY, 'artisan', 'about', '--only=environment'], base_path(), $env + ['APP_ENV' => 'testing'], timeout: 60);
    $process->run();

    return $process;
}

it('refuses to start an HTTP worker without the channel secrets key', function () {
    $process = bootApplication(['CHANNEL_SECRETS_KEY' => '', 'APP_RUNNING_IN_CONSOLE' => 'false']);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('CHANNEL_SECRETS_KEY is not set')
        ->toContain('random_bytes(32)');
});

it('refuses to start with a malformed key and names the variable without its value', function () {
    $process = bootApplication(['CHANNEL_SECRETS_KEY' => 'base64:c2hvcnQta2V5', 'APP_RUNNING_IN_CONSOLE' => 'false']);

    expect($process->getExitCode())->not->toBe(0)
        ->and($output = $process->getOutput().$process->getErrorOutput())->toContain('CHANNEL_SECRETS_KEY must contain base64-encoded 32 random bytes')
        ->and($output)->not->toContain('c2hvcnQta2V5');
});

it('starts with a valid key and lets build-time commands run without one', function () {
    $served = bootApplication(['CHANNEL_SECRETS_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_RUNNING_IN_CONSOLE' => 'false']);
    $build = bootApplication(['CHANNEL_SECRETS_KEY' => '']);

    expect($served->getExitCode())->toBe(0, $served->getErrorOutput())
        ->and($build->getExitCode())->toBe(0, $build->getErrorOutput());
});
