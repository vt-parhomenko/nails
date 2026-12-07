<?php

namespace App\Modules\Clients\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/clients?q&blocked&per_page&cursor (арх. 7.4).
 */
final class ListClientsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxPerPage = (int) config('api.pagination.max_per_page', 100);

        return [
            /** Пошук: ім'я чи його розмовна форма («Лена» знаходить Олену й Альону), розмовна назва клієнта, цифри телефону (від трьох). З пошуком — лише найкращі збіги (до `per_page`), без наступних сторінок. */
            'q' => ['nullable', 'string', 'max:'.ClientFields::QUERY_MAX],
            /** Лише чорний список. */
            'blocked' => ['nullable', 'boolean'],
            /** Розмір сторінки (за замовчуванням 50). */
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$maxPerPage}"],
            /** Курсор наступної сторінки з `meta.next_cursor`. */
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ClientFields::attributes();
    }

    public function search(): ?string
    {
        $q = $this->validated('q');

        return is_string($q) && trim($q) !== '' ? trim($q) : null;
    }

    public function blockedOnly(): bool
    {
        return $this->boolean('blocked');
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? config('api.pagination.per_page', 50));
    }
}
