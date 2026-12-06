<?php

use App\Platform\Support\PhoneNumber;

it('normalizes Ukrainian mobile numbers to E.164', function (string $raw) {
    expect(PhoneNumber::normalizeUaMobile($raw))->toBe('+380671234567');
})->with([
    '+380671234567',
    '+380 67 123 45 67',
    '380671234567',
    '0671234567',
    '067 123-45-67',
    '(067) 123 45 67',
    '  +380671234567  ',
]);

it('rejects numbers that are not Ukrainian mobile ones', function (string $raw) {
    expect(PhoneNumber::normalizeUaMobile($raw))->toBeNull();
})->with([
    'empty' => '',
    'garbage' => 'телефон',
    'too short' => '067123',
    'Kyiv landline' => '+380442345678',
    'Polish mobile' => '+48601234567',
    'too long' => '+3806712345678',
    'overlong input' => str_repeat('1', 40),
]);

it('normalizes any valid Ukrainian number, landlines included, for public contacts', function (string $raw, string $e164) {
    expect(PhoneNumber::normalizeUa($raw))->toBe($e164);
})->with([
    'mobile' => ['067 123 45 67', '+380671234567'],
    'Kyiv landline' => ['(044) 234-56-78', '+380442345678'],
    'international' => ['+380 44 234 5678', '+380442345678'],
]);

it('rejects foreign and invalid numbers for public contacts', function (string $raw) {
    expect(PhoneNumber::normalizeUa($raw))->toBeNull();
})->with([
    'empty' => '',
    'garbage' => 'телефон',
    'too short' => '044123',
    'Polish mobile' => '+48601234567',
    'overlong input' => str_repeat('1', 40),
]);

it('masks phones for logs keeping the country code and the last 4 digits', function () {
    expect(PhoneNumber::mask('+380671234567'))->toBe('+380*****4567')
        ->and(PhoneNumber::mask('067 123 45 67'))->toBe('+380*****4567')
        ->and(PhoneNumber::mask('+48601234567'))->toBe('+486****4567')
        ->and(PhoneNumber::mask('12345'))->toBe('*****')
        ->and(PhoneNumber::mask(''))->toBe('****');
});
