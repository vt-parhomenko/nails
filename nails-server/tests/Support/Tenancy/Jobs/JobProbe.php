<?php

namespace Tests\Support\Tenancy\Jobs;

/**
 * Журнал того, що бачили тестові задачі (воркер виконує їх у процесі тесту).
 */
final class JobProbe
{
    /** @var array<string, array<string, mixed>> */
    public static array $seen = [];

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function record(string $label, array $snapshot): void
    {
        self::$seen[$label] = $snapshot;
    }

    public static function reset(): void
    {
        self::$seen = [];
    }
}
