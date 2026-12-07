<?php

namespace App\Modules\Ai\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Clients\Data\ClientSpokenNames;
use App\Modules\Identity\Data\Member;
use App\Modules\Identity\Enums\MembershipRole;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;

/**
 * Словник підказок розпізнавання мовлення (keyterms, арх. 8.3; задача 1.5.3) — для SttGateway і GET /agent/vocabulary
 * (біасинг вбудованого розпізнавання Android, топ-100).
 *
 * Будується на тенант і видимість учасника (власниця — усі клієнти, майстер студії — свої, VisibleToActor, арх. 5.6), у
 * порядку важливості, бо Nova-3 і Android отримують лише перші 100:
 * 1. розмовні назви клієнтів, які майстер уже обирав (client_aliases) — саме так вона й каже;
 * 2. імена клієнтів (слова імені, що є в довіднику name_variants) за близькістю записів до «зараз» (клієнти з записом
 *    за ai.vocabulary.client_months місяців чи в майбутньому, або створені за цей час; до max_clients);
 * 3. послуги тенанта, їхні розмовні назви (service_aliases) і синоніми довідника (catalog_services.synonyms);
 * 4. статичний доменний список (resources/ai/stt-domain-terms.json, ≈ 60 термінів);
 * 5. розмовні й російські форми імен клієнтів (name_variants: Олена → Лена, Альона…) — по одній формі кожного клієнта
 *    по колу, щоб довгі списки форм одного імені не витісняли інші;
 * 6. решта слів імен (прізвища, прізвиська).
 * Без повторів (без урахування регістру), кожен термін ≤ ai.stt.max_keyterm_length (50) символів, усього ≤
 * ai.stt.max_keyterms (500). Розмовні назви й форми імен з довідника нормалізовані (без «є» й апострофів) — у словник
 * вони йдуть з великої літери.
 *
 * Кеш — сховище за замовчуванням (redis-cache), лише масиви рядків; ключ містить версію тенанта, яку змінює forget()
 * (слухач ResetVocabulary: ClientsChanged, ServicesChanged, AppointmentChanged), і живе ai.vocabulary.cache_ttl — так
 * словник сам підхоплює зсув вікна «12 місяців». Версія — випадковий токен, а не лічильник: якщо redis-cache (allkeys-lru)
 * витіснить її, нова версія не збіжеться зі старим ключем.
 */
final readonly class VocabularyBuilder
{
    public function __construct(
        private TenantDb $tenants,
        private ClientDirectory $clients,
        private ServiceDirectory $services,
        private CacheFactory $cache,
    ) {}

    /**
     * Словник для учасника (з кешу або зібраний у короткій транзакції тенанта).
     *
     * @return list<string>
     */
    public function for(Member $member): array
    {
        $store = $this->cache->store();
        $key = sprintf('ai:vocabulary:%s:%s:%s', $member->tenantId, $this->version($store, $member->tenantId), $member->isOwner() ? 'all' : 'staff:'.$member->staffId);
        $cached = $store->get($key);

        if (is_array($cached) && array_is_list($cached)) {
            return array_values(array_filter($cached, 'is_string'));
        }

        $terms = $this->build($member, CarbonImmutable::now());
        $store->put($key, $terms, max(60, config()->integer('ai.vocabulary.cache_ttl', 21600)));

        return $terms;
    }

    /**
     * Словник усього тенанта (як для власниці) — для бенчу STT на справжньому словнику (ai:stt-bench --tenant).
     *
     * @return list<string>
     */
    public function forTenant(string $tenantId): array
    {
        return $this->for(new Member(id: 'vocabulary', tenantId: $tenantId, userId: 'vocabulary', role: MembershipRole::Owner, staffId: ''));
    }

    /** Скинути словники тенанта (усі видимості): наступне читання збере їх заново. */
    public function forget(string $tenantId): void
    {
        $this->cache->store()->forever(self::versionKey($tenantId), (string) Str::uuid7());
    }

    /**
     * Зібрати словник без кешу.
     *
     * @return list<string>
     */
    public function build(Member $member, CarbonImmutable $now): array
    {
        $months = max(1, config()->integer('ai.vocabulary.client_months', 12));
        $limit = max(0, config()->integer('ai.vocabulary.max_clients', 300));

        [$clients, $services] = $this->tenants->run($member->tenantId, fn (): array => [
            $this->clients->spokenNames($member, $now, $now->subMonthsNoOverflow($months), $limit),
            $this->services->spokenNames(),
        ]);

        $terms = new TermList(config()->integer('ai.stt.max_keyterms', 500), config()->integer('ai.stt.max_keyterm_length', 50));

        foreach ($clients as $client) {
            foreach ($client->aliases as $alias) {
                $terms->add(self::capitalize($alias));
            }
        }

        foreach ($clients as $client) {
            $terms->addAll($client->givenNames);
        }

        foreach ($services as $service) {
            $terms->add($service->name);
            $terms->addAll($service->aliases);
            $terms->addAll($service->synonyms);
        }

        $terms->addAll(self::domainTerms());
        $this->addRoundRobin($terms, array_map(
            fn (ClientSpokenNames $client): array => array_map(fn (string $form): string => self::capitalizeName($form), $client->colloquialForms),
            $clients,
        ));

        foreach ($clients as $client) {
            $terms->addAll($client->otherWords);
        }

        return $terms->all();
    }

    /**
     * Доменний список (resources/ai/stt-domain-terms.json, поле terms).
     *
     * @return list<string>
     */
    public static function domainTerms(): array
    {
        $path = config()->string('ai.vocabulary.domain_terms');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) && is_array($data['terms'] ?? null) ? array_values(array_filter($data['terms'], 'is_string')) : [];
    }

    /**
     * @param  list<list<string>>  $lists
     */
    private function addRoundRobin(TermList $terms, array $lists): void
    {
        for ($round = 0; ! $terms->full(); $round++) {
            $any = false;

            foreach ($lists as $list) {
                if (isset($list[$round])) {
                    $any = true;
                    $terms->add($list[$round]);
                }
            }

            if (! $any) {
                return;
            }
        }
    }

    private function version(Repository $store, string $tenantId): string
    {
        $version = $store->get(self::versionKey($tenantId));

        if (is_string($version) && $version !== '') {
            return $version;
        }

        $store->add(self::versionKey($tenantId), (string) Str::uuid7(), now()->addYear());
        $version = $store->get(self::versionKey($tenantId));

        return is_string($version) && $version !== '' ? $version : 'none';
    }

    private static function versionKey(string $tenantId): string
    {
        return "ai:vocabulary:{$tenantId}:version";
    }

    private static function capitalize(string $term): string
    {
        return mb_strtoupper(mb_substr($term, 0, 1)).mb_substr($term, 1);
    }

    /** «анна-марія» → «Анна-Марія». */
    private static function capitalizeName(string $name): string
    {
        return implode('-', array_map(self::capitalize(...), explode('-', $name)));
    }
}
