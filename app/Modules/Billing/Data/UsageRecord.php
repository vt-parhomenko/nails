<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Enums\UsageStatus;
use InvalidArgumentException;

/**
 * Факт платного виклику (арх. 8.9, крок 3) — рядок usage_events. Вартість — або собівартість у мікродоларах
 * ($costMicros: usage.cost OpenRouter × 10⁶), або сума у валюті провайдера ($costNative + $currency: гривні TurboSMS
 * переводяться в долари за курсом НБУ на дату). $externalId — id генерації OpenRouter (X-Generation-Id) чи id SMS:
 * повтор із тим самим (provider, external_id) не списує вдруге.
 */
final readonly class UsageRecord
{
    public function __construct(
        public string $tenantId,
        public UsageKind $kind,
        public UsagePurpose $purpose,
        public string $provider,
        public string $externalId,
        public ?int $costMicros = null,
        public ?string $costNative = null,
        public ?string $currency = null,
        public CostStatus $costStatus = CostStatus::Final,
        public ?string $model = null,
        public ?int $promptTokens = null,
        public ?int $completionTokens = null,
        public ?int $cachedTokens = null,
        public ?int $reasoningTokens = null,
        /** Секунди аудіо STT, десятковий рядок ('12.5'). */
        public ?string $audioSeconds = null,
        public ?int $smsSegments = null,
        public ?int $latencyMs = null,
        public UsageStatus $status = UsageStatus::Ok,
        public ?string $turnId = null,
        public ?string $outboundMessageId = null,
    ) {
        if (($costMicros === null) === ($costNative === null)) {
            throw new InvalidArgumentException('Pass either costMicros or costNative with currency.');
        }

        if (($costNative === null) !== ($currency === null)) {
            throw new InvalidArgumentException('costNative and currency go together.');
        }

        if ($costMicros !== null && $costMicros < 0) {
            throw new InvalidArgumentException('A cost cannot be negative.');
        }

        if ($status === UsageStatus::Refunded) {
            throw new InvalidArgumentException('A usage is refunded only by CostMeter::refund().');
        }
    }
}
