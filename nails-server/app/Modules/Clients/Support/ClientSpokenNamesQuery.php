<?php

namespace App\Modules\Clients\Support;

use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Clients\Data\ClientSpokenNames;
use App\Modules\Clients\Models\Client;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\JoinClause;

/**
 * Імена клієнтів для словника розпізнавання мовлення (ClientDirectory::spokenNames(), арх. 8.3, задача 1.5.3) у
 * транзакції тенанта: живі видимі клієнти (ClientViews::query(): VisibleToActor, без склеєних і стертих) із записом
 * від $since або створені від $since, за близькістю найближчого запису (чи створення) до $now. Слова імені діляться на
 * імена з довідника name_variants (з їхніми розмовними формами) і решту (прізвища); до них — розмовні назви
 * client_aliases. Три запити: клієнти, назви, форми імен.
 */
final readonly class ClientSpokenNamesQuery
{
    public function __construct(
        private ClientViews $views,
        private ClientAppointments $appointments,
    ) {}

    /**
     * @return list<ClientSpokenNames>
     */
    public function get(Member $member, CarbonImmutable $now, CarbonImmutable $since, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $nowSql = $now->utc()->format('Y-m-d H:i:s.uP');
        $sinceSql = $since->utc()->format('Y-m-d H:i:s.uP');

        $clients = $this->views->query($member)
            ->leftJoinSub($this->appointments->recentClientActivity($now, $since), 'activity', fn (JoinClause $join) => $join->on('activity.client_id', '=', 'clients.id'))
            ->where(fn ($query) => $query->whereNotNull('activity.client_id')->orWhere('clients.created_at', '>=', $sinceSql))
            ->orderByRaw(
                'least(coalesce(activity.distance, \'Infinity\'::float8), case when clients.created_at >= ?::timestamptz then abs(extract(epoch from (clients.created_at - ?::timestamptz)))::float8 else \'Infinity\'::float8 end), clients.id',
                [$sinceSql, $nowSql],
            )
            ->limit($limit)
            ->get(['clients.id', 'clients.display_name']);

        if ($clients->isEmpty()) {
            return [];
        }

        /** @var Connection $db */
        $db = Client::query()->getConnection();
        $ids = array_values($clients->pluck('id')->map(fn ($id): string => (string) $id)->all());
        $aliases = $this->aliases($db, $ids);

        $words = [];

        foreach ($clients as $client) {
            $words[(string) $client->id] = self::words((string) $client->display_name);
        }

        $forms = $this->forms($db, array_values(array_unique(array_merge(...array_map(
            fn (array $list): array => array_map(fn (string $word): string => NameNormalizer::normalize($word), $list),
            array_values($words),
        )))));

        $result = [];

        foreach ($clients as $client) {
            $id = (string) $client->id;
            $given = [];
            $other = [];
            $colloquial = [];
            $own = [];

            foreach ($words[$id] as $word) {
                $normalized = NameNormalizer::normalize($word);
                $own[] = $normalized;

                if (isset($forms[$normalized])) {
                    $given[] = $word;
                    array_push($colloquial, ...$forms[$normalized]);
                } else {
                    $other[] = $word;
                }
            }

            $result[] = new ClientSpokenNames(
                clientId: $id,
                givenNames: array_values(array_unique($given)),
                otherWords: array_values(array_unique($other)),
                colloquialForms: array_values(array_diff(array_unique($colloquial), $own)),
                aliases: $aliases[$id] ?? [],
            );
        }

        return $result;
    }

    /**
     * Слова імені як у картці: літери з апострофом чи дефісом усередині, від двох літер.
     *
     * @return list<string>
     */
    private static function words(string $displayName): array
    {
        preg_match_all("/\\p{L}+(?:['’ʼ`-]\\p{L}+)*/u", $displayName, $matches);

        return array_values(array_unique(array_filter(
            $matches[0],
            fn (string $word): bool => mb_strlen($word) >= 2 && mb_strlen($word) <= NameNormalizer::TOKEN_MAX,
        )));
    }

    /**
     * @param  list<string>  $clientIds
     * @return array<string, list<string>> клієнт → назви, частіші першими
     */
    private function aliases(Connection $db, array $clientIds): array
    {
        $result = [];

        foreach ($db->table('client_aliases')
            ->whereIn('client_id', $clientIds)
            ->orderByDesc('uses')
            ->orderByDesc('last_used_at')
            ->orderBy('alias_normalized')
            ->get(['client_id', 'alias_normalized']) as $row) {
            $result[(string) $row->client_id][] = (string) $row->alias_normalized;
        }

        return $result;
    }

    /**
     * Нормалізоване слово → усі форми його канонічних імен разом із канонами (лише слова, що є в довіднику).
     *
     * @param  list<string>  $tokens
     * @return array<string, list<string>>
     */
    private function forms(Connection $db, array $tokens): array
    {
        $tokens = array_values(array_filter($tokens, fn (string $token): bool => preg_match('/^[а-яіїґ-]{2,30}$/u', $token) === 1));

        if ($tokens === []) {
            return [];
        }

        $rows = $db->select(<<<'SQL'
            with tokens(t) as (select unnest(?::text[])),
            canon(t, name) as (
              select tokens.t, nv.canonical from tokens join name_variants nv on nv.variant = tokens.t
              union
              select tokens.t, tokens.t from tokens where exists (select 1 from name_variants nv where nv.canonical = tokens.t)
            )
            select canon.t, canon.name as form from canon
            union
            select canon.t, nv.variant from canon join name_variants nv on nv.canonical = canon.name
            order by 1, 2
            SQL, ['{'.implode(',', array_map(fn (string $t): string => '"'.$t.'"', $tokens)).'}']);

        $forms = [];

        foreach ($rows as $row) {
            $forms[(string) $row->t][] = (string) $row->form;
        }

        return $forms;
    }
}
