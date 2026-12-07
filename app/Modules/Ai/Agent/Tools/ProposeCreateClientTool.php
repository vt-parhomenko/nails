<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Platform\Support\PhoneNumber;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_create_client (арх. 8.5.3) → create_client: нова клієнтка в довіднику (без запису; із записом —
 * propose_booking з client.new).
 */
final class ProposeCreateClientTool extends ProposalTool
{
    public function name(): string
    {
        return 'propose_create_client';
    }

    public function description(): string
    {
        return 'Запропонувати нову клієнтку в довіднику (без запису): name, phone?, note?. Щоб одразу записати — propose_booking з client.new.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'phone' => $schema->string(),
            'note' => $schema->string(),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_client');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $phone = self::string($arguments, 'phone', 30);
        $normalized = $phone === null ? null : PhoneNumber::normalizeUa($phone);

        if ($phone !== null && $normalized === null) {
            throw ToolError::invalid('phone is not a Ukrainian phone number');
        }

        return [new PlanItem(null, 0, '', PlanItemType::CreateClient, array_filter([
            'name' => self::string($arguments, 'name', 120) ?? throw ToolError::invalid('name is required'),
            'phone' => $normalized,
            'note' => self::string($arguments, 'note', 1000),
        ], static fn (mixed $v): bool => $v !== null))];
    }
}
