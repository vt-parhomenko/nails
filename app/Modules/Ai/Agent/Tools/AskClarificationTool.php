<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * ask_clarification (арх. 8.5.1 крок 7, 8.5.3): завершити хід питанням до майстра, якщо вибір не вміщується в картку
 * (turn.clarification {question, options[]}). Відповідь майстра — нова команда в тій самій сесії.
 */
final class AskClarificationTool extends MasterTool
{
    public function name(): string
    {
        return 'ask_clarification';
    }

    public function description(): string
    {
        return 'Поставити майстру уточнювальне питання (коротко, українською) з варіантами відповіді, якщо без нього не можна скласти план і вибір не вміщується в картку. Після виклику заверши хід без нових інструментів.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->required(),
            'options' => $schema->array()->items($schema->string())->description('До 6 коротких варіантів'),
        ];
    }

    protected function run(Connection $db, array $arguments): array
    {
        $question = self::string($arguments, 'question', 300) ?? throw ToolError::invalid('question is required');
        $options = array_slice(array_values(array_filter(array_map(
            static fn (mixed $o): ?string => is_string($o) && trim($o) !== '' ? mb_substr(trim($o), 0, 60) : null,
            (array) ($arguments['options'] ?? []),
        ))), 0, 6);
        $this->kit->plan->ask($question, $options);

        return ['asked' => true, 'note_uk' => (string) __('agent.tools.clarification_note')];
    }
}
