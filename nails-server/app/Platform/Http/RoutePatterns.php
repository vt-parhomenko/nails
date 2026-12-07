<?php

namespace App\Platform\Http;

/**
 * Шаблони параметрів маршрутів API (routes/api.php).
 */
final class RoutePatterns
{
    /**
     * UUID у нижньому регістрі — так їх повертає PostgreSQL і віддає API. Інший рядок у шляху — 404 ще до контролера
     * (і до запиту в БД, де не-UUID дав би помилку 22P02).
     */
    public const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
}
