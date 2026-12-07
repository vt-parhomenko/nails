<?php

namespace App\Modules\Ai\Evals;

use App\Modules\Ai\Enums\AgentTurnInput;
use App\Modules\Ops\Data\EvalFixturePatch;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Кейс evals агента майстра — рядок evals/datasets/*.jsonl (арх. 8.10; задача 1.5.7; формат — evals/README.md):
 *
 *   {id, fixture: solo_basic|studio, now?, actor?: owner|m_*, input, input_type?: voice_device|text, context?,
 *    patch?: [{comment|client_name: ключ, text}], expected: {kind: plan|answer|clarification|no_action, items?, calls?},
 *    tags[], ci?}
 *
 * Ключі фікстури (s_*, c_*, a_*, m_*) — замість id: кожен кейс отримує свій новий кабінет.
 */
final readonly class EvalCase
{
    public const array KINDS = ['plan', 'answer', 'clarification', 'no_action'];

    /**
     * @param  array<string, string>  $context  screen, date, appointment, client, master (ключі фікстури)
     * @param  list<EvalFixturePatch>  $patches
     * @param  array<string, mixed>  $expected
     * @param  list<string>  $tags
     */
    public function __construct(
        public string $id,
        public string $fixture,
        public CarbonImmutable $now,
        public string $actor,
        public string $input,
        public AgentTurnInput $inputType,
        public array $context,
        public array $patches,
        public array $expected,
        public array $tags,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data, string $defaultNow): self
    {
        $id = self::string($data, 'id', '/^[a-z0-9][a-z0-9._-]{0,79}$/');
        $expected = $data['expected'] ?? null;

        if (! is_array($expected) || ! in_array($expected['kind'] ?? null, self::KINDS, true)) {
            throw new InvalidArgumentException("{$id}: expected.kind must be one of ".implode(', ', self::KINDS).'.');
        }

        foreach (['items', 'calls'] as $list) {
            if (isset($expected[$list]) && (! is_array($expected[$list]) || ! array_is_list($expected[$list]))) {
                throw new InvalidArgumentException("{$id}: expected.{$list} must be a list.");
            }
        }

        foreach ($expected['items'] ?? [] as $item) {
            if (! is_array($item) || ! is_string($item['type'] ?? null)) {
                throw new InvalidArgumentException("{$id}: every expected item needs a type.");
            }
        }

        try {
            $now = CarbonImmutable::parse(is_string($data['now'] ?? null) ? $data['now'] : $defaultNow);
        } catch (Throwable) {
            throw new InvalidArgumentException("{$id}: now is not an ISO moment.");
        }

        $input = trim(self::string($data, 'input'));
        $type = AgentTurnInput::tryFrom(is_string($data['input_type'] ?? null) ? $data['input_type'] : AgentTurnInput::VoiceDevice->value);

        if ($input === '' || mb_strlen($input) > 2000 || $type === null || $type === AgentTurnInput::VoiceServer) {
            throw new InvalidArgumentException("{$id}: input must be 1–2000 characters of voice_device or text.");
        }

        $context = [];

        foreach ((array) ($data['context'] ?? []) as $key => $value) {
            if (! in_array($key, ['screen', 'date', 'appointment', 'client', 'master'], true) || ! is_string($value)) {
                throw new InvalidArgumentException("{$id}: unknown context {$key}.");
            }

            $context[$key] = $value;
        }

        $patches = [];

        foreach ((array) ($data['patch'] ?? []) as $patch) {
            $kind = is_array($patch) ? array_values(array_intersect([EvalFixturePatch::COMMENT, EvalFixturePatch::CLIENT_NAME], array_keys($patch)))[0] ?? null : null;

            if ($kind === null || ! is_string($patch[$kind]) || ! is_string($patch['text'] ?? null) || mb_strlen($patch['text']) > 2000) {
                throw new InvalidArgumentException("{$id}: patch needs comment or client_name with a text.");
            }

            $patches[] = new EvalFixturePatch($kind, $patch[$kind], $patch['text']);
        }

        return new self(
            id: $id,
            fixture: self::string($data, 'fixture', '/^[a-z_]{1,40}$/'),
            now: $now,
            actor: is_string($data['actor'] ?? null) ? $data['actor'] : 'owner',
            input: $input,
            inputType: $type,
            context: $context,
            patches: $patches,
            expected: $expected,
            tags: array_values(array_filter((array) ($data['tags'] ?? []), 'is_string')),
        );
    }

    public function tagged(string $tag): bool
    {
        return in_array($tag, $this->tags, true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function string(array $data, string $key, ?string $pattern = null): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) || ($pattern !== null && preg_match($pattern, $value) !== 1)) {
            throw new InvalidArgumentException("Eval case: {$key} is missing or malformed.");
        }

        return $value;
    }
}
