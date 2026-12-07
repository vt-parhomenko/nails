<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * remove_plan_item (арх. 8.5.3): прибрати пункт плану, що формується в цьому ході чи відкритий у сесії («ні, Надю не
 * треба»). Після ходу майстер бачить оновлену картку.
 */
final class RemovePlanItemTool extends ProposalTool
{
    public function name(): string
    {
        return 'remove_plan_item';
    }

    public function description(): string
    {
        return 'Прибрати пункт із плану (свого чи відкритого плану сесії) за seq («ні, Надю не треба»).';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['seq' => $schema->integer()->min(1)->required()];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.remove_plan_item');
    }

    protected function items(Connection $db, array $arguments): array
    {
        return [];
    }

    protected function run(Connection $db, array $arguments): array
    {
        $seq = $arguments['seq'] ?? null;

        if (! is_numeric($seq)) {
            throw ToolError::invalid('seq is required');
        }

        $plan = $this->kit->plan->remove($db, (int) $seq);

        return ['removed_seq' => (int) $seq, 'plan' => $this->overview($plan), 'note_uk' => (string) __('agent.tools.proposed_note')];
    }
}
