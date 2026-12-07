<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Plan\CardRenderer;

/**
 * Інформаційна картка відповіді (turn.answer {card}, арх. 8.5.1 крок 7, 8.5.4; задача 1.5.5): детермінована, лише з
 * даних інструментів читання цього ходу (ToolCallLog), текст моделі в неї не потрапляє. Схема — card_schema 1:
 *
 *   {card_schema: 1, kind: "answer", title, blocks: [{type, …, fallback_text}]}
 *
 * Блоки — з набору арх. 8.5.4: lines, slot_chips (тап відкриває швидкий запис — чип несе start, staff_id, service_id,
 * addon_ids), warning. Кожен блок має fallback_text, тож старий застосунок покаже текстом блок, якого ще не знає.
 * Однакові виклики (той самий інструмент з тими самими аргументами) не дублюють блоки. Без жодного блоку — картки
 * немає, лишається turn.message. Якщо хід прочитав підозрілий текст від клієнтки (задача 1.5.8), картка починається з
 * попередження (warning) — навіть коли інших блоків немає. Планова картка з пунктами й підтвердженням — 1.5.6 (CardRenderer).
 */
final class AnswerCard
{
    public const int SCHEMA = 1;

    /** Скільки блоків ще показуємо (решта — у тексті моделі). */
    private const int MAX_BLOCKS = 12;

    /**
     * Підозрілий текст від клієнток, прочитаний ходом (задача 1.5.8), — блоки warning на початку картки.
     *
     * @param  list<array{source: string, label: string, signals: list<string>}>  $notices
     * @return array<string, mixed>|null
     */
    public static function from(ToolCallLog $log, array $notices = []): ?array
    {
        $blocks = CardRenderer::notices($notices);
        $title = null;
        $seen = [];

        foreach ($log->calls() as $call) {
            if ($call['card'] === [] || ($call['result']['ok'] ?? false) !== true) {
                continue;
            }

            $key = $call['name'].':'.json_encode($call['arguments']);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $title ??= $call['title'];

            foreach ($call['card'] as $block) {
                if (count($blocks) < self::MAX_BLOCKS + count($notices)) {
                    $blocks[] = $block;
                }
            }
        }

        if ($blocks === []) {
            return null;
        }

        return [
            'card_schema' => self::SCHEMA,
            'kind' => 'answer',
            'title' => $title,
            'blocks' => $blocks,
        ];
    }
}
