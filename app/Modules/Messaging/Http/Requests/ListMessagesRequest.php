<?php

namespace App\Modules\Messaging\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Validator;

/**
 * GET /api/v1/conversations/{id}/messages?per_page&cursor (арх. 7.4, задача 2.1.3).
 */
final class ListMessagesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxPerPage = (int) config('api.pagination.max_per_page', 100);

        return [
            /** Розмір сторінки (за замовчуванням 50). */
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$maxPerPage}"],
            /** Курсор попередніх (старших) повідомлень з `meta.next_cursor`. */
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (FeedCursor::given($this->input('cursor')) && $this->cursor() === null) {
                $validator->errors()->add('cursor', (string) __('conversations.errors.cursor'));
            }
        }];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? config('api.pagination.per_page', 50));
    }

    public function cursor(): ?Cursor
    {
        return FeedCursor::parse($this->input('cursor'), 'created_at');
    }
}
