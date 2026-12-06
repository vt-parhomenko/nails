<?php

use Tests\Support\OpenApi\OpenApiContract;

/*
 * Контроль валідатора OpenApiConformanceTest: він справді знаходить розбіжності з контрактом, тож порожній список
 * розбіжностей там щось доводить.
 */

it('reports wrong types, missing and unknown keys', function () {
    $usage = '{"data":{"remaining_percent":"72","state":"full","period_ends_on":"2026-12-31","extra":1}}';

    expect(OpenApiContract::problems('GET api/v1/usage', 200, 'application/json', $usage))->toBe([
        'GET api/v1/usage 200: $.data.ai_daily_limit_reached: обов\'язкового ключа немає',
        'GET api/v1/usage 200: $.data.remaining_percent: string замість integer',
        'GET api/v1/usage 200: $.data.state: "full" не з enum',
        'GET api/v1/usage 200: $.data.extra: ключа немає в контракті',
    ]);
});

it('reports an undocumented status, a wrong content type and a wrong problem extension', function () {
    $problem = '{"type":"about:blank","title":"x","status":401,"code":"unauthenticated","alternatives":"no"}';

    expect(OpenApiContract::problems('GET api/v1/usage', 418, 'application/problem+json', '{}'))->toHaveCount(1)
        ->and(OpenApiContract::problems('GET api/v1/usage', 200, 'text/html; charset=UTF-8', '<p></p>'))->toHaveCount(1)
        ->and(OpenApiContract::problems('GET api/v1/usage', 401, 'application/problem+json', $problem))
        ->toBe(['GET api/v1/usage 401: $.alternatives: string замість array'])
        ->and(OpenApiContract::problems('GET api/v1/nothing', 200, 'application/json', '{}'))->toHaveCount(1);
});
