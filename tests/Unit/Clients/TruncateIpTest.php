<?php

use App\Modules\Clients\Actions\RecordClientConsent;

/*
 * Мінімізація ПД у згоді клієнта (арх. 15.2): IPv4 — до /24, IPv6 — до /48, не IP — null.
 */

it('truncates IP addresses before they are stored with a consent', function (?string $ip, ?string $expected) {
    expect(RecordClientConsent::truncateIp($ip))->toBe($expected);
})->with([
    ['203.0.113.77', '203.0.113.0'],
    ['2001:db8:85a3:8d3:1319:8a2e:370:7348', '2001:db8:85a3::'],
    ['::1', '::'],
    ['not-an-ip', null],
    ['', null],
    [null, null],
]);
