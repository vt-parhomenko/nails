<?php

namespace App\Modules\Messaging\Http\Requests;

use App\Modules\Messaging\Data\ConversationFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * GET /api/v1/conversations?filter=attention|all&staff&per_page&cursor (арх. 7.4, задача 2.1.3).
 */
final class ListConversationsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxPerPage = (int) config('api.pagination.max_per_page', 100);

        return [
            /** `attention` — лише розмови, що чекають на майстра («Потребують уваги»); `all` (за замовчуванням) — усі. */
            'filter' => ['nullable', 'in:attention,all'],
            /** Розмови клієнток цього майстра (`staff_id`). Майстру студії — лише власний id (інакше 403); невідомий — 422. */
            'staff' => ['nullable', 'uuid'],
            /** Розмір сторінки (за замовчуванням 50). */
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$maxPerPage}"],
            /** Курсор наступної сторінки з `meta.next_cursor`. */
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (FeedCursor::given($this->input('cursor')) && FeedCursor::parse($this->input('cursor'), 'last_message_at') === null) {
                $validator->errors()->add('cursor', (string) __('conversations.errors.cursor'));
            }
        }];
    }

    public function filter(): ConversationFilter
    {
        $staff = $this->validated('staff');

        return new ConversationFilter(
            attentionOnly: $this->validated('filter') === 'attention',
            staffId: is_string($staff) ? strtolower($staff) : null,
            perPage: (int) ($this->validated('per_page') ?? config('api.pagination.per_page', 50)),
            cursor: FeedCursor::parse($this->input('cursor'), 'last_message_at'),
        );
    }
}
