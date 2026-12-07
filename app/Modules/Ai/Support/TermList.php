<?php

namespace App\Modules\Ai\Support;

/**
 * Упорядкований список термінів словника STT з межами (арх. 8.3): без повторів без урахування регістру, пробіли
 * стиснуто, термін довший за $maxLength чи з символами, крім літер, цифр, пробілу, дефіса й апострофа, пропускається,
 * після $maxTerms нові не додаються.
 */
final class TermList
{
    /** @var list<string> */
    private array $terms = [];

    /** @var array<string, true> */
    private array $seen = [];

    public function __construct(
        private readonly int $maxTerms,
        private readonly int $maxLength,
    ) {}

    public function add(string $term): void
    {
        if ($this->full()) {
            return;
        }

        $term = trim((string) preg_replace('/\s+/u', ' ', $term));

        if ($term === '' || mb_strlen($term) > $this->maxLength || preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} '’ʼ-]*$/u", $term) !== 1) {
            return;
        }

        $key = mb_strtolower($term);

        if (isset($this->seen[$key])) {
            return;
        }

        $this->seen[$key] = true;
        $this->terms[] = $term;
    }

    /**
     * @param  iterable<string>  $terms
     */
    public function addAll(iterable $terms): void
    {
        foreach ($terms as $term) {
            $this->add($term);
        }
    }

    public function full(): bool
    {
        return count($this->terms) >= $this->maxTerms;
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return $this->terms;
    }
}
