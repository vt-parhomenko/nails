<?php

namespace App\Modules\Billing\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * Офіційний курс НБУ (fx:sync-nbu, арх. 8.9): GET {url}?valcode=USD&date=YYYYMMDD&json →
 * [{"r030":840,"rate":45.1116,"cc":"USD","exchangedate":"07.12.2026"}] (перевірено 06.12.2026). Курс на завтра НБУ
 * публікує по обіді; до того відповідь — порожній масив.
 */
final readonly class NbuRates
{
    public function __construct(private HttpFactory $http, private string $url) {}

    /**
     * Гривень за 1 долар на дату або null, якщо курс ще не встановлено.
     *
     * @throws RuntimeException НБУ недоступний чи відповів не так, як очікувалося
     */
    public function usd(CarbonImmutable $date): ?string
    {
        $response = $this->http->acceptJson()->connectTimeout(5)->timeout(20)->retry(2, 1000, throw: false)
            ->get($this->url, ['valcode' => 'USD', 'date' => $date->format('Ymd'), 'json' => '']);
        $data = $response->successful() ? $response->json() : null;

        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException("NBU rates answered HTTP {$response->status()} without a list.");
        }

        foreach ($data as $row) {
            if (is_array($row) && ($row['cc'] ?? null) === 'USD' && ($row['exchangedate'] ?? null) === $date->format('d.m.Y')) {
                $rate = Decimal::fromJson($row['rate'] ?? null);

                if ($rate === null || Decimal::scaled($rate, 6) <= 0) {
                    throw new RuntimeException('NBU answered an invalid USD rate.');
                }

                return $rate;
            }
        }

        return null;
    }
}
