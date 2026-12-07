<?php

namespace App\Modules\Ai\Http\Requests;

use App\Modules\Ai\Data\ActionLogFilter;
use App\Modules\Ai\Enums\ActionLogActor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * GET /api/v1/action-log?actor[]&staff&plan&per_page&cursor (арх. 7.4, задача 1.6.6).
 */
final class ListActionLogRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxPerPage = (int) config('api.pagination.max_per_page', 100);

        return [
            /**
             * Хто зробив: `assistant` — помічник, `staff` — майстер вручну, `client` — клієнтка (сторінка запису, посилання,
             * Telegram), `system` — автоматично чи служба підтримки. Без параметра — усі.
             */
            'actor' => ['nullable', 'array'],
            'actor.*' => [Rule::enum(ActionLogActor::class)],
            /** Дії цього майстра (`staff_id`) — сам чи через помічника. Майстру студії доступний лише власний id; невідомий — 422. */
            'staff' => ['nullable', 'uuid'],
            /** Зміни одного плану помічника (`plan.id` рядка журналу). Невідомий чи чужий план — 422. */
            'plan' => ['nullable', 'uuid'],
            /** Розмір сторінки (за замовчуванням 50). */
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$maxPerPage}"],
            /** Курсор наступної сторінки з `meta.next_cursor`. */
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    /**
     * Курсор — лише той, що видав цей список (id рядка журналу): підроблений не доходить до БД.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $value = $this->input('cursor');

            if (is_string($value) && $value !== '' && $this->cursor() === null) {
                $validator->errors()->add('cursor', (string) __('action_log.errors.cursor'));
            }
        }];
    }

    public function filter(): ActionLogFilter
    {
        $actors = $this->validated('actor');

        return new ActionLogFilter(
            actors: is_array($actors)
                ? array_map(static fn (string $a): ActionLogActor => ActionLogActor::from($a), array_values(array_unique(array_map('strval', $actors))))
                : [],
            staffId: self::id($this->validated('staff')),
            planId: self::id($this->validated('plan')),
            perPage: (int) ($this->validated('per_page') ?? config('api.pagination.per_page', 50)),
            cursor: $this->cursor(),
        );
    }

    private function cursor(): ?Cursor
    {
        $cursor = Cursor::fromEncoded($this->input('cursor'));

        if ($cursor === null || array_keys($cursor->toArray()) !== ['id', '_pointsToNextItems']) {
            return null;
        }

        $id = $cursor->parameter('id');

        return is_string($id) && Str::isUuid($id) ? $cursor : null;
    }

    private static function id(mixed $value): ?string
    {
        return is_string($value) ? strtolower($value) : null;
    }
}
