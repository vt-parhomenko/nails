<?php

namespace App\Modules\Messaging\Http\Requests;

use App\Modules\Messaging\Enums\ChannelKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /api/v1/conversations/{id}/messages {text, channel?} з Idempotency-Key (арх. 7.4, 7.8; задача 2.1.3).
 */
final class SendMessageRequest extends FormRequest
{
    /** Найдовший текст відповіді: ліміт Telegram 4096 мінус префікс «{Ім'я} (майстер):». */
    public const int MAX_TEXT = 4000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Текст відповіді клієнтці, простим текстом. */
            'text' => ['required', 'string', 'max:'.self::MAX_TEXT],
            /**
             * Канал: без параметра — канал розмови (як і варто відповідати). `sms` — лише явним вибором, коли бот
             * недоступний; поки SMS немає — 422 `channel_unavailable`.
             */
            'channel' => ['nullable', Rule::enum(ChannelKind::class)],
        ];
    }

    public function text(): string
    {
        return trim((string) $this->validated('text'));
    }

    public function channel(): ?ChannelKind
    {
        $channel = $this->validated('channel');

        return is_string($channel) ? ChannelKind::from($channel) : null;
    }

    /**
     * Текст із самих пробілів — порожній.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (is_string($this->input('text')) && trim($this->input('text')) === '') {
                $validator->errors()->add('text', (string) __('conversations.errors.text_empty'));
            }
        }];
    }
}
