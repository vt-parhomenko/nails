<?php

namespace App\Modules\Clients\Support;

use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Clients\Contracts\ClientMatcher;
use App\Modules\Clients\Data\ClientMatch;
use App\Modules\Clients\Data\ClientMatchQuery;
use App\Modules\Clients\Data\ClientView;
use App\Modules\Clients\Enums\ClientMatchType;
use App\Modules\Clients\Models\Client;
use App\Modules\Identity\Data\Member;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;

/**
 * ClientMatcher (арх. 8.5.5; задача 1.5.5). Кандидатів дає той самий пошук, що й API клієнтів (ClientViews::search:
 * кожне слово — початок слова імені чи будь-якої форми з name_variants, розмовна назва, описка, цифри телефону), з
 * фільтрами агента. Далі кожного кандидата оцінюємо:
 * - схожість — середнє за словами запиту: точна розмовна назва 1, слово імені 1, початок слова імені 0,9, канонічне ім'я
 *   цієї форми 0,85 («Лена» → Олена), початок розмовної назви 0,8, інша форма того самого імені 0,75 («Лена» →
 *   Альона), початок форми 0,7, описка 0,6; лише цифри — 1;
 * - давність — 1 − днів від останнього виконаного візиту / 365 (без візитів — 0);
 * - частота — виконаних візитів / 10, не більше 1.
 * Ранг = 0,6 × схожість + 0,25 × давність + 0,15 × частота [П]; точний збіг з розмовною назвою, яку майстер сам
 * закріпив (client_aliases), додає 1 — кандидат обраний заздалегідь (арх. 8.5.5, п. 6).
 *
 * Латиниця в запиті («Lena») транслітерується; якщо так нікого не знайдено — шукаємо як написано.
 */
final readonly class RankedClientMatcher implements ClientMatcher
{
    /** Скільки кандидатів брати з пошуку до ранжування. */
    private const int CANDIDATES = 40;

    public function __construct(
        private ClientViews $views,
        private ClientAppointments $appointments,
        private DatabaseManager $db,
    ) {}

    public function match(Member $member, ClientMatchQuery $query, CarbonImmutable $now): array
    {
        $constrain = function (Builder $clients) use ($query): void {
            /** @var Builder<Client> $clients */
            if ($query->hadVisits) {
                $clients->where('clients.completed_visits_count', '>', 0);
            }

            if ($query->serviceIds !== []) {
                $clients->whereIn('clients.id', $this->appointments->clientIdsWithServices($query->serviceIds));
            }
        };

        $text = Transliteration::hasLatin($query->text) ? Transliteration::toCyrillic($query->text) : $query->text;
        $candidates = $this->views->search($member, $text, false, self::CANDIDATES, $constrain);

        if ($candidates === [] && $text !== $query->text) {
            $text = $query->text;
            $candidates = $this->views->search($member, $text, false, self::CANDIDATES, $constrain);
        }

        if ($candidates === []) {
            return [];
        }

        $connection = $this->db->connection(TenantDb::CONNECTION);
        $aliases = $this->aliases($candidates);
        $tokens = NameNormalizer::tokens($text);
        $forms = [];
        $canonicals = [];

        foreach ($tokens as $token) {
            $forms[$token] = NameVariants::formsOf($connection, $token);
            $canonicals[$token] = NameVariants::canonicalsOf($connection, $token);
        }

        $matches = [];

        foreach ($candidates as $client) {
            [$similarity, $type, $pinned] = self::similarity($client, $tokens, $forms, $canonicals, $aliases[$client->id] ?? []);
            $recency = $client->lastVisitAt === null ? 0.0 : max(0.0, 1 - $client->lastVisitAt->diffInDays($now, true) / 365);
            $frequency = min(1.0, $client->completedVisitsCount / 10);
            $score = 0.6 * $similarity + 0.25 * $recency + 0.15 * $frequency + ($pinned ? 1.0 : 0.0);

            $matches[] = new ClientMatch($client, $type, $pinned, round($similarity, 3), round($score, 4));
        }

        usort($matches, static fn (ClientMatch $a, ClientMatch $b): int => [$b->score, $b->client->lastVisitAt?->getTimestamp() ?? 0, $a->client->displayName, $a->client->id]
            <=> [$a->score, $a->client->lastVisitAt?->getTimestamp() ?? 0, $b->client->displayName, $b->client->id]);

        return array_slice($matches, 0, $query->limit);
    }

    /**
     * @param  list<string>  $tokens
     * @param  array<string, list<string>>  $forms  слово запиту → форми його канонічних імен
     * @param  array<string, list<string>>  $canonicals  слово запиту → його канонічні імена
     * @param  list<string>  $aliases  розмовні назви клієнта (нормалізовані)
     * @return array{float, ClientMatchType, bool}
     */
    private static function similarity(ClientView $client, array $tokens, array $forms, array $canonicals, array $aliases): array
    {
        if ($tokens === []) {
            return [1.0, ClientMatchType::Phone, false];
        }

        $words = preg_split('/[\s-]+/u', NameNormalizer::normalize($client->displayName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sum = 0.0;
        $weakest = [2.0, ClientMatchType::Name];
        $pinned = true;

        foreach ($tokens as $token) {
            [$score, $type] = self::tokenScore($token, $words, $forms[$token] ?? [$token], $canonicals[$token] ?? [], $aliases);
            $sum += $score;
            $pinned = $pinned && $type === ClientMatchType::Alias && $score === 1.0;

            if ($score < $weakest[0]) {
                $weakest = [$score, $type];
            }
        }

        return [$sum / count($tokens), $weakest[1], $pinned];
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $forms
     * @param  list<string>  $canonicals
     * @param  list<string>  $aliases
     * @return array{float, ClientMatchType}
     */
    private static function tokenScore(string $token, array $words, array $forms, array $canonicals, array $aliases): array
    {
        $startsWith = static fn (array $haystack, string $needle): bool => array_filter($haystack, static fn (string $w): bool => str_starts_with($w, $needle)) !== [];
        $otherForms = array_values(array_diff($forms, [$token]));

        return match (true) {
            in_array($token, $aliases, true) => [1.0, ClientMatchType::Alias],
            in_array($token, $words, true) => [1.0, ClientMatchType::Name],
            $startsWith($words, $token) => [0.9, ClientMatchType::Name],
            array_intersect($canonicals, $words) !== [] => [0.85, ClientMatchType::Variant],
            $startsWith($aliases, $token) => [0.8, ClientMatchType::Alias],
            array_intersect($otherForms, $words) !== [] => [0.75, ClientMatchType::Variant],
            array_filter($otherForms, static fn (string $form): bool => $startsWith($words, $form)) !== [] => [0.7, ClientMatchType::Variant],
            default => [0.6, ClientMatchType::Fuzzy],
        };
    }

    /**
     * Розмовні назви кандидатів (client_aliases), нормалізовані.
     *
     * @param  list<ClientView>  $candidates
     * @return array<string, list<string>>
     */
    private function aliases(array $candidates): array
    {
        /** @var Connection $connection */
        $connection = $this->db->connection(TenantDb::CONNECTION);
        $rows = $connection->table('client_aliases')
            ->whereIn('client_id', array_map(static fn (ClientView $c): string => $c->id, $candidates))
            ->get(['client_id', 'alias_normalized']);

        $result = [];

        foreach ($rows as $row) {
            $result[(string) $row->client_id][] = (string) $row->alias_normalized;
        }

        return $result;
    }
}
