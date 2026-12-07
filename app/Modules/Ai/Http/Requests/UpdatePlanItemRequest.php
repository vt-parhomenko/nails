<?php

namespace App\Modules\Ai\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/v1/agent/plans/{id}/items/{seq} (арх. 8.5.1 крок 8; задача 1.5.6): рівно одна правка — select, toggle, edit
 * чи exclude — з ключем блоку картки (key) і значенням. Версія плану — у заголовку If-Match.
 */
final class UpdatePlanItemRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Вибір у блоці choice (key `client`, value — id клієнтки) чи slot_chips (key `start`, value — `start` чипа). */
            'select' => ['required_without_all:toggle,edit,exclude', 'prohibits:toggle,edit,exclude', 'array:key,value'],
            'select.key' => ['required_with:select', 'string', 'max:40'],
            'select.value' => ['present_with:select'],
            /** Перемикач toggle: key `enabled` (пункт) чи `notify_client`, value — true/false. */
            'toggle' => ['required_without_all:select,edit,exclude', 'prohibits:select,edit,exclude', 'array:key,value'],
            'toggle.key' => ['required_with:toggle', 'string', 'max:40'],
            'toggle.value' => ['present_with:toggle'],
            /** Редагування: text / sms_text розсилки (рядок) чи work / breaks дня розкладу ([{start, end}]). */
            'edit' => ['required_without_all:select,toggle,exclude', 'prohibits:select,toggle,exclude', 'array:key,value'],
            'edit.key' => ['required_with:edit', 'string', 'max:40'],
            'edit.value' => ['present_with:edit'],
            /** Прибрати отримувачку розсилки: key `recipient`, value — client_id блоку contact_action. */
            'exclude' => ['required_without_all:select,toggle,edit', 'prohibits:select,toggle,edit', 'array:key,value'],
            'exclude.key' => ['required_with:exclude', 'string', 'max:40'],
            'exclude.value' => ['present_with:exclude'],
        ];
    }

    /**
     * @return array{string, string, mixed} [операція, ключ, значення]
     */
    public function change(): array
    {
        foreach (['select', 'toggle', 'edit', 'exclude'] as $operation) {
            $change = $this->validated($operation);

            if (is_array($change)) {
                return [$operation, (string) ($change['key'] ?? ''), $change['value'] ?? null];
            }
        }

        return ['', '', null];
    }
}
