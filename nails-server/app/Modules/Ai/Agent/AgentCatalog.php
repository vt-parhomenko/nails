<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Data\ServiceSpokenNames;

/**
 * Каталог послуг тенанта для агента майстра (арх. 8.5.2): активні послуги в порядку position з розмовними назвами
 * (service_aliases), синонімами довідника, додатковими й складом комбо. Його бачить модель у статичній частині
 * промпту (до 100 позицій), його ж шукає get_services і find_clients (service_hint: «та, що з педикюром»).
 * Читається один раз на хід у транзакції тенанта.
 */
final class AgentCatalog
{
    /** @var list<ServiceDetails>|null */
    private ?array $services = null;

    /** @var array<string, ServiceSpokenNames> */
    private array $spoken = [];

    /** @var array<string, list<string>> */
    private array $addons = [];

    /** @var array<string, list<string>> */
    private array $comboItems = [];

    public function __construct(private readonly ServiceDirectory $directory) {}

    /**
     * Викликати в транзакції тенанта.
     *
     * @return list<ServiceDetails>
     */
    public function services(): array
    {
        if ($this->services === null) {
            $this->services = $this->directory->activeServices();

            foreach ($this->directory->spokenNames() as $names) {
                $this->spoken[$names->serviceId] = $names;
            }

            $ids = array_map(static fn (ServiceDetails $s): string => $s->id, $this->services);
            $this->addons = $this->directory->addonIdsForMany($ids);
            $this->comboItems = $this->directory->comboItemIdsForMany($ids);
        }

        return $this->services;
    }

    public function find(string $serviceId): ?ServiceDetails
    {
        foreach ($this->services() as $service) {
            if ($service->id === $serviceId) {
                return $service;
            }
        }

        return null;
    }

    /**
     * Розмовні назви й синоніми послуги (без самої назви), без повторів.
     *
     * @return list<string>
     */
    public function aliases(string $serviceId): array
    {
        $this->services();
        $names = $this->spoken[$serviceId] ?? null;

        if ($names === null) {
            return [];
        }

        $own = mb_strtolower($names->name);

        return array_values(array_unique(array_filter(
            [...$names->aliases, ...$names->synonyms],
            static fn (string $alias): bool => mb_strtolower($alias) !== $own,
        )));
    }

    /** @return list<string> */
    public function addonIds(string $serviceId): array
    {
        $this->services();

        return $this->addons[$serviceId] ?? [];
    }

    /** @return list<string> */
    public function comboItemIds(string $serviceId): array
    {
        $this->services();

        return $this->comboItems[$serviceId] ?? [];
    }

    /**
     * Послуги, чия назва, розмовна назва чи синонім містить кожне слово запиту (без урахування регістру, апострофів і
     * «ʼ»). Порожній запит — усі.
     *
     * @return list<ServiceDetails>
     */
    public function search(?string $query): array
    {
        $words = self::words((string) $query);

        if ($words === []) {
            return $this->services();
        }

        return array_values(array_filter($this->services(), function (ServiceDetails $service) use ($words): bool {
            $haystack = self::normalize(implode(' | ', [$service->name, ...$this->aliases($service->id)]));

            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}{2,}/u', self::normalize($text), $matches);

        // Корінь слова без закінчення: «педикюром» → «педикюр», «манікюру» → «манікюр».
        return array_values(array_unique(array_map(static fn (string $w): string => mb_strlen($w) > 5 ? mb_substr($w, 0, mb_strlen($w) - 2) : $w, $matches[0])));
    }

    private static function normalize(string $text): string
    {
        return strtr(mb_strtolower($text, 'UTF-8'), ['ʼ' => '', '’' => '', "'" => '', '`' => '', 'ё' => 'е']);
    }
}
