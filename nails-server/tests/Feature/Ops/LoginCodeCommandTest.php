<?php

use App\Modules\Identity\Support\LoginCodes;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Schema\Seed;

/*
 * auth:login-code (задача 1.1.4, арх. 7.3): одноразовий код на 15 хв для наявного користувача; у сховищі —
 * лише HMAC, у журналі — замаскований телефон і жодного коду. Перевірку коду використає 1.1.8.
 */

function issuedCode(string $phone, ?string &$output = null): string
{
    expect(Artisan::call('auth:login-code', ['phone' => $phone]))->toBe(0);

    // BufferedOutput::fetch() очищає буфер, тож вивід читаємо один раз.
    $output = Artisan::output();
    preg_match('/: (\d{6}) \(/u', $output, $matches);

    return $matches[1] ?? throw new RuntimeException('No code in the output: '.$output);
}

it('prints a 6-digit one-time code for an existing user and accepts it exactly once', function () {
    Seed::user('+380671234567');

    $code = issuedCode('067 123 45 67', $output);
    $codes = app(LoginCodes::class);

    expect($code)->toMatch('/^\d{6}$/')
        ->and($output)->toContain('+380671234567')->toContain('15 хв')
        ->and($codes->verify('+380671234567', $code))->toBeTrue()
        ->and($codes->verify('+380671234567', $code))->toBeFalse();
});

it('keeps only an HMAC of the code in the cache', function () {
    Seed::user('+380671234567');
    $code = issuedCode('+380671234567');

    $stored = cache()->get('auth:login-code:'.hash('sha256', '+380671234567'));

    expect($stored)->toBeString()->toHaveLength(64)
        ->and($stored)->not->toContain($code)
        ->and($stored)->not->toBe(hash('sha256', '+380671234567|'.$code));
});

it('expires the code after 15 minutes', function () {
    Seed::user('+380671234567');
    $code = issuedCode('+380671234567');

    $this->travel(15)->minutes();
    $this->travel(1)->seconds();

    expect(app(LoginCodes::class)->verify('+380671234567', $code))->toBeFalse();
});

it('burns the code after 5 attempts, counting the successful one too', function () {
    Seed::user('+380671234567');
    $code = issuedCode('+380671234567');
    $codes = app(LoginCodes::class);
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $attempt) {
        expect($codes->verify('+380671234567', $wrong))->toBeFalse();
    }

    expect($codes->verify('+380671234567', $code))->toBeFalse();

    // Новий код скидає лічильник: 4 помилки й правильний код укладаються в 5 спроб.
    $code = issuedCode('+380671234567');
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $attempt) {
        $codes->verify('+380671234567', $wrong);
    }

    expect($codes->verify('+380671234567', $code))->toBeTrue();
});

it('replaces the previous code when a new one is issued', function () {
    Seed::user('+380671234567');
    $first = issuedCode('+380671234567');

    do {
        $second = issuedCode('+380671234567');
    } while ($second === $first);

    $codes = app(LoginCodes::class);

    expect($codes->verify('+380671234567', $first))->toBeFalse()
        ->and($codes->verify('+380671234567', $second))->toBeTrue();
});

it('does not issue codes for unknown, disabled or invalid phones', function (?string $phone, string $message) {
    Seed::user('+380501112233');
    Seed::db()->table('users')->insert(['phone_e164' => '+380631112233', 'disabled_at' => now()]);

    $this->artisan('auth:login-code', ['phone' => $phone])
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'unknown' => ['+380671234567', 'Користувача з таким телефоном немає'],
    'disabled' => ['+380631112233', 'Користувача вимкнено'],
    'not a mobile number' => ['12345', 'українським мобільним номером'],
]);

it('logs the call with a masked phone and never the code', function () {
    Seed::user('+380671234567');
    $code = issuedCode('+380671234567');

    $this->artisan('auth:login-code', ['phone' => '+380501112233'])->assertFailed();

    $entries = Seed::db()->table('ops_audit_log')->orderBy('id')->get();

    expect($entries->map(fn (object $e) => [$e->command, $e->args, $e->exit_code])->all())->toBe([
        ['auth:login-code', '{"phone": "+380*****4567"}', 0],
        ['auth:login-code', '{"phone": "+380*****2233"}', 1],
    ])
        ->and($entries->pluck('args')->implode(' '))->not->toContain($code);
});
