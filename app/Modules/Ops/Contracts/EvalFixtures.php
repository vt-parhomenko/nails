<?php

namespace App\Modules\Ops\Contracts;

use App\Modules\Ops\Data\EvalFixture;
use App\Modules\Ops\Data\EvalFixturePatch;

/**
 * Кабінет для одного кейсу evals агента майстра (арх. 8.10; задача 1.5.7): новий тенант з фікстури evals/fixtures
 * (solo_basic, studio), створений тими самими Actions, що й застосунок, з поправками кейсу (коментар клієнтки, ім'я з
 * веб-форми — кейси інджекшену 1.5.8). «Зараз» — годинник застосунку на момент виклику; фікстура повертає його на місце.
 *
 * Лише в середовищах eval і testing: тенант створюється під nails_ops (арх. 5.5), а записи в минулому — з переведеним
 * годинником.
 */
interface EvalFixtures
{
    /**
     * @param  list<EvalFixturePatch>  $patches
     */
    public function create(string $fixture, array $patches = []): EvalFixture;

    /** «Зараз» фікстури за замовчуванням (ISO з поясом) — для кейсів без власного now. */
    public function defaultNow(string $fixture): string;

    /**
     * Назви фікстур і їхні ключі (s_*, c_*, a_*, m_*) — для перевірки датасетів.
     *
     * @return array<string, list<string>>
     */
    public function keys(): array;
}
