<?php

use App\Modules\Tenants\Support\InstagramUsername;
use App\Modules\Tenants\Support\ViberLink;

/*
 * Розбір публічних контактів профілю (задача 1.2.12, арх. 7.4): Instagram — ім'я або посилання на профіль,
 * Viber — посилання з Viber або номер телефону.
 */

it('takes an Instagram username as is or extracts it from a profile link', function (string $input) {
    expect(InstagramUsername::fromInput($input))->toBe('olena.nails');
})->with([
    'plain' => 'olena.nails',
    'upper case' => 'Olena.Nails',
    'with @' => '@olena.nails',
    'padded' => '  olena.nails ',
    'bare link' => 'instagram.com/olena.nails',
    'www link' => 'www.instagram.com/olena.nails/',
    'https link' => 'https://www.instagram.com/olena.nails',
    'share link with query' => 'https://www.instagram.com/olena.nails?igsh=MWx2bzZ0bWdxOWx6dQ==',
    'mobile link' => 'http://m.instagram.com/olena.nails/',
    'short domain' => 'https://instagr.am/olena.nails',
    'stories link' => 'https://instagram.com/stories/olena.nails/3141592653',
    'link with @' => 'instagram.com/@olena.nails',
]);

it('rejects values that are not an Instagram profile', function (string $input) {
    expect(InstagramUsername::fromInput($input))->toBeNull();
})->with([
    'empty' => '',
    'cyrillic' => 'олена',
    'space' => 'olena nails',
    'too long' => str_repeat('a', 31),
    'other site' => 'https://facebook.com/olena.nails',
    'look-alike host' => 'https://instagram.com.evil.example/olena.nails',
    'post link' => 'https://www.instagram.com/p/C1a2b3c4d5e/',
    'reel link' => 'instagram.com/reel/C1a2b3c4d5e',
    'no profile' => 'https://instagram.com/',
    'javascript' => 'javascript:alert(1)',
]);

it('keeps a link copied from Viber as is', function (string $input) {
    expect(ViberLink::fromInput($input))->toBe(trim($input));
})->with([
    'chat deep link' => 'viber://chat?number=%2B380671234567',
    'add deep link' => 'viber://add?number=380671234567',
    'invite link' => 'https://invite.viber.com/?g2=AQBc1Kc%2BL6b6Q0',
    'short link' => ' https://vb.me/olena-nails ',
]);

it('turns a Ukrainian mobile number into a Viber chat deep link', function (string $input) {
    expect(ViberLink::fromInput($input))->toBe('viber://chat?number=%2B380671234567');
})->with([
    '+380671234567',
    '067 123 45 67',
    '(067) 123-45-67',
    '380671234567',
]);

it('rejects other Viber values', function (string $input) {
    expect(ViberLink::fromInput($input))->toBeNull();
})->with([
    'empty' => '',
    'plain http' => 'http://vb.me/olena',
    'javascript' => 'javascript:alert(1)',
    'no target' => 'viber://',
    'spaces inside' => 'viber://chat?number=+380 67',
    'landline' => '044 234 56 78',
    'foreign number' => '+48601234567',
    'word' => 'olena',
    'too long' => 'https://vb.me/'.str_repeat('a', 250),
]);
