<?php

namespace App\Modules\Messaging\Http\Requests;

use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

/**
 * Курсор сторінки скриньки чи стрічки (задача 2.1.3): лише той, що видав цей список, — момент сортування з
 * мікросекундами й id; підроблений не доходить до БД.
 */
final class FeedCursor
{
    private const string MOMENT = '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d{1,6})?([+-]\d{2}(:?\d{2})?|Z)?$/';

    public static function parse(mixed $encoded, string $momentKey): ?Cursor
    {
        $cursor = is_string($encoded) && $encoded !== '' ? Cursor::fromEncoded($encoded) : null;

        if ($cursor === null) {
            return null;
        }

        $keys = array_keys($cursor->toArray());
        sort($keys);
        $expected = [$momentKey, '_pointsToNextItems', 'id'];
        sort($expected);

        if ($keys !== $expected) {
            return null;
        }

        $id = $cursor->parameter('id');
        $moment = $cursor->parameter($momentKey);

        return is_string($id) && Str::isUuid($id) && is_string($moment) && preg_match(self::MOMENT, $moment) === 1 ? $cursor : null;
    }

    public static function given(mixed $encoded): bool
    {
        return is_string($encoded) && $encoded !== '';
    }
}
