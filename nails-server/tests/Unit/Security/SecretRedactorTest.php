<?php

use App\Platform\Security\RedactSecretsInLogs;
use App\Platform\Security\SecretRedactor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;

/*
 * Маскування ПД і секретів у журналах (арх. 14.5, загальний критерій 7 плану).
 */

function redactRecord(string $message, array $context = []): LogRecord
{
    return (new SecretRedactor)(new LogRecord(new DateTimeImmutable, 'test', Level::Error, $message, $context));
}

it('masks Ukrainian phone numbers in any usual notation', function (string $phone) {
    $message = redactRecord("Клієнт {$phone} записався")->message;

    expect($message)->toBe('Клієнт +380*****4567 записався');
})->with([
    '+380671234567',
    '380671234567',
    '0671234567',
    '+380 67 123 45 67',
    '+38 (067) 123-45-67' => '+380 (67) 123-45-67',
]);

it('masks access tokens, JWT and bot tokens', function (string $secret) {
    expect(redactRecord("value={$secret} end")->message)->toBe('value='.SecretRedactor::REDACTED.' end');
})->with([
    'sanctum token' => '019adf3e-1c2b-7cde-8f00-1234567890ab|'.str_repeat('a1B2', 12),
    'jwt' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
    'telegram bot token' => '1234567890:AAH5x_example-bot-token-value-0123456789',
]);

it('masks a bot token inside a Bot API URL', function () {
    // Задача 2.1.1 (арх. 13.2.1): у шляху /bot<токен>/ межі слова перед цифрами немає.
    expect(redactRecord('GET https://api.telegram.org/bot1234567890:AAH5x_example-bot-token-value-0123456789/getMe failed')->message)
        ->toBe('GET https://api.telegram.org/bot'.SecretRedactor::REDACTED.'/getMe failed');
});

it('masks the appointment manage code in paths and URLs', function () {
    $redacted = SecretRedactor::REDACTED;

    expect(redactRecord('GET https://example.ua/b/Ab3dEf9hIjKl failed')->message)->toBe("GET https://example.ua/b/{$redacted} failed")
        ->and(redactRecord('POST /api/public/v1/b/Ab3dEf9hIjKl/reschedule')->message)->toBe("POST /api/public/v1/b/{$redacted}/reschedule")
        ->and(redactRecord('/b/Ab3dEf9hIjKl.ics')->message)->toBe("/b/{$redacted}.ics")
        // Сторінки зі slug і інші шляхи — без змін.
        ->and(redactRecord('GET /demo/book and /b/short')->message)->toBe('GET /demo/book and /b/short');
});

it('masks the bearer authorization scheme', function () {
    expect(redactRecord('Authorization: Bearer abc.def|ghi')->message)->toBe('Authorization: Bearer '.SecretRedactor::REDACTED);
});

it('masks sensitive context keys, login codes and nested values', function () {
    $record = redactRecord('login', [
        'token' => 'x|y',
        'Authorization' => 'Bearer z',
        'code' => '123456',
        'status_code' => 422,
        'nested' => ['phone' => '+380671234567', 'password' => 'p'],
        'code_label' => 'validation_failed',
    ]);

    expect($record->context)->toBe([
        'token' => SecretRedactor::REDACTED,
        'Authorization' => SecretRedactor::REDACTED,
        'code' => SecretRedactor::REDACTED,
        'status_code' => 422,
        'nested' => ['phone' => '+380*****4567', 'password' => SecretRedactor::REDACTED],
        'code_label' => 'validation_failed',
    ]);
});

it('replaces exceptions with a redacted summary', function () {
    $e = new RuntimeException('insert into clients values (+380671234567)', 7, new LogicException('Bearer secret-token'));

    $summary = redactRecord('failed', ['exception' => $e])->context['exception'];

    expect($summary['class'])->toBe(RuntimeException::class)
        ->and($summary['message'])->toBe('insert into clients values (+380*****4567)')
        ->and($summary['previous']['message'])->toBe('Bearer '.SecretRedactor::REDACTED)
        ->and($summary['trace'])->each->toBeString();
});

it('logs a query exception without bindings and without row values from PostgreSQL DETAIL', function () {
    config(['logging.channels.redaction_probe' => [
        'driver' => 'monolog',
        'handler' => TestHandler::class,
        'tap' => [RedactSecretsInLogs::class],
    ]]);

    // Як для з'єднання без mask_bindings_in_exception_messages: Laravel підставляє значення в SQL повідомлення,
    // а PostgreSQL для ролі з BYPASSRLS повторює значення ключа в DETAIL.
    $driverError = new PDOException("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"clients_phone_unique\"\n"
        .'DETAIL:  Key (tenant_id, display_name, phone_e164)=(019adf3e-1c2b-7cde-8f00-1234567890ab, Ірина Коваль, +380671234567) already exists.');
    $e = new QueryException('pgsql', 'insert into clients (tenant_id, display_name, phone_e164) values (?, ?, ?)',
        ['019adf3e-1c2b-7cde-8f00-1234567890ab', 'Ірина Коваль', '+380671234567'], $driverError);

    $logger = Log::channel('redaction_probe');
    $handler = $logger->getLogger()->getHandlers()[0];
    // Так пише обробник винятків Laravel (Handler::reportThrowable).
    $logger->error($e->getMessage(), ['exception' => $e]);

    $record = $handler->getRecords()[0];
    $logged = json_encode([$record->message, $record->context], JSON_UNESCAPED_UNICODE);

    expect($e->getMessage())->toContain('Ірина Коваль')
        ->and($logged)->not->toContain('Ірина')->not->toContain('671234567')
        ->and($record->message)->toContain('clients_phone_unique')
        ->toContain('SQL: insert into clients (tenant_id, display_name, phone_e164) values (?, ?, ?)')
        ->toContain('DETAIL:  '.SecretRedactor::REDACTED)
        ->and($record->context['exception']['message'])->toBe($record->message);
});

it('masks the value PostgreSQL could not parse', function () {
    $message = redactRecord('SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: "Ірина Коваль"')->message;

    expect($message)->toBe('SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: "'.SecretRedactor::REDACTED.'"');
});

it('keeps PostgreSQL DETAIL without row values, such as deadlock diagnostics', function () {
    $message = "ERROR:  deadlock detected\nDETAIL:  Process 12 waits for ShareLock on transaction 34; blocked by process 56.";

    expect(redactRecord($message)->message)->toBe($message);
});

it('is attached to the log channels', function () {
    config(['logging.channels.redaction_probe' => [
        'driver' => 'monolog',
        'handler' => TestHandler::class,
        'tap' => [RedactSecretsInLogs::class],
    ]]);

    $logger = Log::channel('redaction_probe');
    $handler = $logger->getLogger()->getHandlers()[0];
    $logger->warning('Код для {phone}: {code}', ['phone' => '+380671234567', 'code' => '654321']);

    expect($handler->getRecords()[0]->message)->toBe('Код для {phone}: {code}')
        ->and($handler->getRecords()[0]->context)->toBe(['phone' => '+380*****4567', 'code' => SecretRedactor::REDACTED])
        ->and(config('logging.channels.stderr.tap'))->toContain(RedactSecretsInLogs::class);
});
