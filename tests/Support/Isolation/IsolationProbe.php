<?php

namespace Tests\Support\Isolation;

/**
 * Один запит матриці ізоляції (арх. 5.7, задача 1.2.8): маршрут, хто його шле (учасник тенанта «свого» TenantFixture
 * чи анонім), що саме і які статуси допустимі. Відповідь у будь-якому разі не має містити позначок іншого тенанта.
 *
 * Заповнювачі: `{uuid}` у заголовках — новий UUID на кожну відправку (Idempotency-Key), `{login_code}` у тілі —
 * одноразовий код входу власниці (видає той, хто шле).
 */
final readonly class IsolationProbe
{
    public const string OWNER = 'owner';

    public const string MASTER = 'master';

    /** Окремий токен власниці: POST /auth/logout відкликає його. */
    public const string LOGOUT = 'logout';

    /** Без токена: вхід, публічний API, сторінка запису. */
    public const string ANONYMOUS = 'anonymous';

    /**
     * @param  string  $route  «МЕТОД шлях маршруту», параметри — {}: `GET api/v1/appointments/{}`
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @param  list<int>  $expect  допустимі статуси
     * @param  bool  $e2e  чи слати й у E2E проти FrankenPHP (вхід і вихід там не потрібні: токени видає фікстура)
     */
    public function __construct(
        public string $route,
        public string $label,
        public string $actor,
        public string $method,
        public string $uri,
        public array $body = [],
        public array $headers = [],
        public array $expect = [200],
        public bool $e2e = true,
        public bool $html = false,
    ) {}
}
