<?php

use App\Platform\Support\PhoneNumber;

/*
 * Коди операторів із config/booking.php (арх. 11.4): сторінка запису підказує людині за цим списком, а приймає
 * номер сервер (phone:UA,mobile). Код, який libphonenumber не вважає мобільним, сторінка пропускала б, а сервер
 * відхиляв, — тож кожен код зі списку має давати дійсний мобільний номер.
 */

it('lists only codes that libphonenumber accepts as Ukrainian mobile', function () {
    $codes = require dirname(__DIR__, 3).'/config/booking.php';

    expect($codes['mobile_operator_codes'])->not->toBeEmpty()->each->toMatch('/^\d{2}$/');

    foreach ($codes['mobile_operator_codes'] as $code) {
        expect(PhoneNumber::normalizeUaMobile("0{$code}1234567"))->toBe("+380{$code}1234567", "code 0{$code}");
    }
});
