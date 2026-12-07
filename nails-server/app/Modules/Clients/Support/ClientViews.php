<?php

namespace App\Modules\Clients\Support;

use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Clients\Data\ClientMergeView;
use App\Modules\Clients\Data\ClientView;
use App\Modules\Clients\Enums\MergeReason;
use App\Modules\Clients\Models\Client;
use App\Modules\Identity\Data\Member;
use App\Platform\Support\Casts\PostgresTextArray;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\CursorPaginator;

/**
 * Читання клієнтів для API майстра (арх. 4.5, 5.6, 7.4) у транзакції тенанта запиту: лише живі (не склеєні й не
 * стерті) клієнти, яких учасник бачить (VisibleToActor).
 *
 * Пошук (арх. 8.5.5, задача 1.2.6): кожне слово запиту має збігтися з початком слова в імені (search_name) — саме
 * слово чи будь-яка форма його канонічного імені з name_variants («Лена» → «Олена», «Альона»), — або з початком
 * розмовної назви клієнта (client_aliases), або бути схожим на слово імені (word_similarity, від 4 літер). Цифри
 * запиту (від трьох) — частина номера. Порядок: збіг назви, точний початок, схожість, потім давність візиту.
 */
final readonly class ClientViews
{
    /** Найменше цифр, за якими шукаємо телефон. */
    public const int MIN_PHONE_DIGITS = 3;

    /** Поріг word_similarity для слів, яких немає серед форм імені (описки). */
    private const float FUZZY_THRESHOLD = 0.7;

    /** Розмовна назва клієнта починається з цього слова. */
    private const string ALIAS_PREFIX = 'exists (select 1 from client_aliases a where a.tenant_id = clients.tenant_id and a.client_id = clients.id and a.alias_normalized like ?)';

    /** Розмовна назва клієнта — саме це слово. */
    private const string ALIAS_EXACT = 'exists (select 1 from client_aliases a where a.tenant_id = clients.tenant_id and a.client_id = clients.id and a.alias_normalized = ?)';

    public function __construct(
        private ClientAppointments $appointments,
        private DatabaseManager $db,
    ) {}

    public function find(Member $member, string $clientId): ?ClientView
    {
        $client = $this->query($member)->find($clientId);

        return $client === null ? null : self::view($client);
    }

    /**
     * Усі видимі клієнти за ім'ям (курсорні сторінки). Моделі, а не ClientView: курсор наступної сторінки береться
     * з полів сортування (search_name, id).
     *
     * @return CursorPaginator<int, Client>
     */
    public function page(Member $member, bool $blockedOnly, int $perPage): CursorPaginator
    {
        /** @var CursorPaginator<int, Client> $page */
        $page = $this->query($member)
            ->when($blockedOnly, fn (Builder $query) => $query->whereNotNull('blocked_at'))
            ->orderBy('search_name')
            ->orderBy('id')
            ->cursorPaginate($perPage);

        return $page;
    }

    /**
     * Найкращі збіги пошуку, щонайбільше $limit. $constrain — додаткові умови для агента (ClientMatcher, 1.5.5: «вже
     * була в нас», «та, що з педикюром»).
     *
     * @param  (Closure(Builder<Client>): mixed)|null  $constrain
     * @return list<ClientView>
     */
    public function search(Member $member, string $search, bool $blockedOnly, int $limit, ?Closure $constrain = null): array
    {
        $tokens = NameNormalizer::tokens($search);
        $digits = (string) preg_replace('/\D+/', '', $search);

        if ($tokens === [] && strlen($digits) < self::MIN_PHONE_DIGITS) {
            return [];
        }

        $connection = $this->db->connection(TenantDb::CONNECTION);
        $query = $this->query($member)->when($blockedOnly, fn (Builder $q) => $q->whereNotNull('blocked_at'));

        if ($constrain !== null) {
            $constrain($query);
        }

        $score = ['0'];
        $scoreBindings = [];

        foreach ($tokens as $token) {
            $patterns = [];

            foreach (NameVariants::formsOf($connection, $token) as $form) {
                array_push($patterns, $form.'%', '% '.$form.'%', '%-'.$form.'%');
            }

            $query->where(function (Builder $match) use ($patterns, $token): void {
                $match->whereRaw('clients.search_name like any (?::text[])', [PostgresTextArray::format($patterns)])
                    ->orWhereRaw(self::ALIAS_PREFIX, [$token.'%']);

                if (mb_strlen($token) >= 4) {
                    $match->orWhereRaw('word_similarity(?, clients.search_name) >= ?', [$token, self::FUZZY_THRESHOLD]);
                }
            });

            $score[] = '(case when '.self::ALIAS_EXACT.' then 3 else 0 end)';
            $score[] = '(case when clients.search_name like ? then 2 else 0 end)';
            $score[] = '(case when clients.search_name like any (?::text[]) then 1 else 0 end)';
            $score[] = 'word_similarity(?, clients.search_name)';
            array_push($scoreBindings, $token, $token.'%', PostgresTextArray::format(['% '.$token.'%', '%-'.$token.'%']), $token);
        }

        if (strlen($digits) >= self::MIN_PHONE_DIGITS) {
            $query->where('clients.phone_e164', 'like', '%'.$digits.'%');
        }

        $clients = $query
            ->select('clients.*')
            ->selectRaw('('.implode(' + ', $score).') as search_score', $scoreBindings)
            ->orderByDesc('search_score')
            ->orderByRaw('clients.last_visit_at desc nulls last')
            ->orderBy('clients.search_name')
            ->orderBy('clients.id')
            ->limit($limit)
            ->get();

        return array_values($clients->map(static fn (Client $client): ClientView => self::view($client))->all());
    }

    /**
     * Склейка з обома картками (зокрема склеєного клієнта, якого вже немає в списках) — для відповіді склейки
     * й роз'єднання; їх виконує лише власник, тож видимість не обмежується.
     */
    public function merge(string $mergeId): ?ClientMergeView
    {
        $merge = $this->db->connection(TenantDb::CONNECTION)->table('client_merges')->where('id', $mergeId)->first();

        if ($merge === null) {
            return null;
        }

        $clients = Client::query()->whereKey([$merge->from_client_id, $merge->into_client_id])->get()->keyBy('id');
        $from = $clients->get((string) $merge->from_client_id);
        $into = $clients->get((string) $merge->into_client_id);

        if (! $from instanceof Client || ! $into instanceof Client) {
            return null;
        }

        return new ClientMergeView(
            id: (string) $merge->id,
            fromClientId: $from->id,
            intoClientId: $into->id,
            reason: MergeReason::from((string) $merge->reason),
            createdAt: CarbonImmutable::parse((string) $merge->created_at),
            revertedAt: $merge->reverted_at === null ? null : CarbonImmutable::parse((string) $merge->reverted_at),
            fromClient: self::view($from),
            intoClient: self::view($into),
        );
    }

    /**
     * Живі клієнти, яких учасник бачить.
     *
     * @return Builder<Client>
     */
    public function query(Member $member): Builder
    {
        return Client::query()
            ->withGlobalScope('visible_to_actor', new VisibleToActor($member, $this->appointments))
            ->whereNull('clients.merged_into_id')
            ->whereNull('clients.erased_at');
    }

    public static function view(Client $client): ClientView
    {
        return new ClientView(
            id: $client->id,
            displayName: $client->display_name,
            phoneE164: $client->phone_e164,
            notes: $client->notes,
            firstChannel: $client->first_channel,
            createdByStaffId: $client->created_by_staff_id,
            preferredStaffId: $client->preferred_staff_id,
            blockedAt: $client->blocked_at?->toImmutable(),
            blockedReason: $client->blocked_reason,
            blockedBy: $client->blocked_by,
            visitsCount: $client->visits_count,
            completedVisitsCount: $client->completed_visits_count,
            noShowCount: $client->no_show_count,
            lastVisitAt: $client->last_visit_at?->toImmutable(),
            createdAt: CarbonImmutable::make($client->created_at) ?? CarbonImmutable::now(),
            version: $client->version,
        );
    }
}
