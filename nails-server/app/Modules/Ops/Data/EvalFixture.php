<?php

namespace App\Modules\Ops\Data;

/**
 * Створений кабінет кейсу evals (задача 1.5.7): тенант, учасники (owner і ключі майстрів m_*) і відповідність ключів
 * фікстури (s_*, c_*, a_*, m_*) справжнім id.
 */
final readonly class EvalFixture
{
    /**
     * @param  array<string, array{user_id: string, staff_id: string, membership_id: string}>  $actors  owner, m_* → учасник
     * @param  array<string, string>  $keys  ключ фікстури → id
     */
    public function __construct(
        public string $name,
        public string $tenantId,
        public string $mode,
        public array $actors,
        public array $keys,
    ) {}

    /** Ключ фікстури за id (для нормалізації плану) або null. */
    public function keyOf(string $id): ?string
    {
        $key = array_search($id, $this->keys, true);

        return is_string($key) ? $key : null;
    }
}
