<?php

namespace App\Modules\Ai\Agent;

use RuntimeException;

/**
 * Очікувана помилка інструмента агента (арх. 8.5.3): модель отримує {ok: false, error, message_uk} і може виправитися
 * (інший ref, коротший період, інша послуга). Не збій — у журнал не пишеться.
 */
final class ToolError extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $data  що ще знати моделі (наприклад, найближчі альтернативи)
     */
    public function __construct(public readonly string $error, public readonly string $messageUk, public readonly array $data = [])
    {
        parent::__construct($error);
    }

    public static function unknownRef(mixed $ref): self
    {
        $shown = is_scalar($ref) ? mb_substr((string) $ref, 0, 20) : '?';

        return new self('unknown_ref', (string) __('agent.tools.unknown_ref', ['ref' => $shown]));
    }

    public static function invalid(string $details): self
    {
        return new self('invalid_arguments', (string) __('agent.tools.invalid_arguments', ['details' => $details]));
    }

    public static function invalidDate(): self
    {
        return new self('invalid_date', (string) __('agent.tools.invalid_date'));
    }

    public static function invalidTime(): self
    {
        return new self('invalid_time', (string) __('agent.tools.invalid_time'));
    }

    public static function rangeTooLong(int $days): self
    {
        return new self('range_too_long', (string) __('agent.tools.range_too_long', ['days' => $days]));
    }

    public static function masterNotAllowed(): self
    {
        return new self('master_not_allowed', (string) __('agent.tools.master_not_allowed'));
    }

    /**
     * @return array{ok: false, error: string, message_uk: string}
     */
    public function toResult(): array
    {
        return ['ok' => false, 'error' => $this->error, 'message_uk' => $this->messageUk] + $this->data;
    }
}
