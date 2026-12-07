<?php

namespace App\Modules\Ai\Plan;

/**
 * Примітивні блоки картки card_schema 1 (арх. 8.5.4): header, lines, diff_row, toggle, choice, slot_chips,
 * text_editable, warning, contact_action. У кожного є fallback_text — застосунок, що не знає блоку, покаже його текстом.
 * key блоку — що змінює PATCH /agent/plans/{id}/items/{seq} (select / toggle / edit / exclude).
 */
final class Blocks
{
    /**
     * @return array<string, mixed>
     */
    public static function header(string $text): array
    {
        return ['type' => 'header', 'text' => $text, 'fallback_text' => $text];
    }

    /**
     * @param  list<string>  $lines
     * @return array<string, mixed>
     */
    public static function lines(array $lines): array
    {
        return ['type' => 'lines', 'lines' => $lines, 'fallback_text' => implode("\n", $lines)];
    }

    /**
     * «мітка: було → стане».
     *
     * @return array<string, mixed>
     */
    public static function diffRow(string $label, string $before, string $after): array
    {
        return ['type' => 'diff_row', 'label' => $label, 'before' => $before, 'after' => $after, 'fallback_text' => "{$label}: {$before} → {$after}"];
    }

    /**
     * @return array<string, mixed>
     */
    public static function toggle(string $key, string $label, bool $value): array
    {
        $state = (string) __($value ? 'agent.plan.on' : 'agent.plan.off');

        return ['type' => 'toggle', 'key' => $key, 'label' => $label, 'value' => $value, 'fallback_text' => "{$label}: {$state}"];
    }

    /**
     * @param  list<array{value: string, label: string, hint: string|null}>  $options
     * @return array<string, mixed>
     */
    public static function choice(string $key, string $label, array $options, ?string $selected): array
    {
        $texts = array_map(static fn (array $o): string => $o['label'].($o['hint'] === null ? '' : " ({$o['hint']})"), $options);

        return [
            'type' => 'choice',
            'key' => $key,
            'label' => $label,
            'options' => $options,
            'selected' => $selected,
            'fallback_text' => $label.': '.implode('; ', $texts),
        ];
    }

    /**
     * Чипи вільного часу: тап обирає альтернативу (PATCH select {key, value: start}).
     *
     * @param  list<array{start: string, date: string, time: string, recommended: bool}>  $slots
     * @return array<string, mixed>
     */
    public static function slotChips(string $key, string $label, array $slots): array
    {
        $mark = (string) __('agent.card.recommended_mark');

        return [
            'type' => 'slot_chips',
            'key' => $key,
            'label' => $label,
            'slots' => array_map(static fn (array $s): array => [
                'start' => $s['start'],
                'date' => $s['date'],
                'time' => $s['time'],
                'recommended' => $s['recommended'],
            ], $slots),
            'fallback_text' => $label.': '.implode(', ', array_map(static fn (array $s): string => $s['time'].($s['recommended'] ? $mark : ''), $slots)),
        ];
    }

    /**
     * Редагований текст розсилки з вкладками «месенджер» і «SMS».
     *
     * @return array<string, mixed>
     */
    public static function textEditable(string $key, string $label, string $value, string $smsKey, string $smsValue): array
    {
        return [
            'type' => 'text_editable',
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'sms_key' => $smsKey,
            'sms_value' => $smsValue,
            'fallback_text' => $value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function warning(string $text): array
    {
        return ['type' => 'warning', 'text' => $text, 'fallback_text' => $text];
    }

    /**
     * Ручні дії майстра щодо клієнтки (арх. 8.5.4, 8.5.7 сценарій 5, етап 1): зателефонувати, SMS зі свого телефона
     * (smsto: з уже персоналізованим sms_body), поділитися, скопіювати текст. Без телефона — лише поділитися й
     * скопіювати.
     *
     * @return array<string, mixed>
     */
    public static function contactAction(string $clientId, string $label, ?string $phone, string $text, string $smsBody): array
    {
        $actions = $phone === null ? ['share', 'copy'] : ['call', 'sms', 'share', 'copy'];

        return [
            'type' => 'contact_action',
            'key' => 'recipient',
            'client_id' => $clientId,
            'label' => $label,
            'phone' => $phone,
            'text' => $text,
            'sms_body' => $smsBody,
            'actions' => $actions,
            'fallback_text' => $label.': '.$text,
        ];
    }
}
