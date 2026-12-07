<?php

namespace App\Modules\Ai\Support;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\PendingStep;

/**
 * Найгірша оцінка вхідних токенів кроку для перевірки бюджету й лімітів до виклику (арх. 8.9, крок 1): байти UTF-8
 * інструкцій, повідомлень (з викликами й результатами інструментів) і визначень інструментів / ai.estimate.bytes_per_token.
 * Для кирилиці (2 байти на літеру) це ≈ 0,67 токена на літеру — з запасом щодо типових токенізаторів.
 */
final class PromptSize
{
    public static function tokens(PendingStep $step, int $toolBytes): int
    {
        $bytes = strlen((string) $step->instructions) + $toolBytes;

        foreach ($step->messages as $message) {
            $bytes += strlen((string) $message->content) + 16;

            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    $bytes += strlen($call->name) + strlen(self::json($call->arguments));
                }
            }

            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    $bytes += strlen($result->name) + strlen(is_string($result->result) ? $result->result : self::json($result->result));
                }
            }
        }

        return intdiv($bytes + config()->integer('ai.estimate.bytes_per_token', 3) - 1, max(1, config()->integer('ai.estimate.bytes_per_token', 3)));
    }

    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
