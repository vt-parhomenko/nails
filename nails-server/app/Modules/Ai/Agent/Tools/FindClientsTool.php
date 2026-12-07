<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Clients\Contracts\ClientMatcher;
use App\Modules\Clients\Data\ClientMatch;
use App\Modules\Clients\Data\ClientMatchQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * find_clients (арх. 8.5.3, 8.5.5): кандидатки за тим, як майстер назвав клієнтку («Лена», «Надя Коваль», «Lena»,
 * цифри телефону) — ClientMatcher модуля Clients (форми імені, розмовні назви, описки, транслітерація; ранг за
 * схожістю, давністю й частотою; закріплена майстром назва — pinned). Фільтри: «вже була в нас» (had_visits) і «та, що з
 * педикюром» (service_hint → послуги каталогу). Нікого з had_visits — схожі без цього фільтра (similar_without_had_visits)
 * і пропозиція створити нову клієнтку. Повних телефонів модель не бачить — лише phone_tail.
 */
final class FindClientsTool extends MasterTool
{
    public function __construct(
        ToolKit $kit,
        private readonly ClientMatcher $matcher,
        private readonly ClientAppointments $appointments,
    ) {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'find_clients';
    }

    public function description(): string
    {
        return 'Знайти клієнтку за іменем, розмовною формою («Лена», «Надя»), прізвищем чи цифрами телефону. Повертає кандидаток (c_ref) з типом збігу, останнім візитом і послугою, кількістю візитів, останніми цифрами телефону, чорним списком і найближчим записом. pinned=true — цю назву майстер уже закріпив за клієнткою. Кілька кандидаток — не обирай сама.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Як майстер назвав клієнтку: ім\'я, прізвище, розмовна форма або цифри телефону')->required(),
            'had_visits' => $schema->boolean()->description('true — лише ті, що вже були (виконаний візит): «вона вже була в нас»'),
            'service_hint' => $schema->string()->description('Послуга, з якою клієнтка була: «та, що з педикюром» → «педикюр»'),
            'limit' => $schema->integer()->min(1)->max(10)->description('Скільки кандидаток (типово 5)'),
        ];
    }

    protected function statusText(array $arguments): ?string
    {
        $query = self::string($arguments, 'query', 40);

        return $query === null ? null : (string) __('agent.status.find_clients', ['query' => $query]);
    }

    protected function run(Connection $db, array $arguments): array
    {
        $query = self::string($arguments, 'query', 100) ?? throw ToolError::invalid('query is required');
        $hadVisits = self::bool($arguments, 'had_visits');
        $limit = self::int($arguments, 'limit', 5, 1, 10);
        $hint = self::string($arguments, 'service_hint', 60);
        $serviceIds = $hint === null ? [] : array_map(static fn (ServiceDetails $s): string => $s->id, $this->kit->catalog->search($hint));
        $member = $this->ctx()->member;

        $matches = $this->matcher->match($member, new ClientMatchQuery($query, $hadVisits, $serviceIds, $limit), $this->ctx()->now);
        $result = [
            'query' => $query,
            'candidates' => $this->candidates($db, $matches),
        ];

        if ($hint !== null && $serviceIds === []) {
            $result['service_hint_unmatched'] = true;
        }

        if ($matches === [] && ($hadVisits || $serviceIds !== [])) {
            $similar = $this->matcher->match($member, new ClientMatchQuery($query, false, [], $limit), $this->ctx()->now);
            $result['similar_without_filters'] = $this->candidates($db, $similar);
        }

        if ($matches === []) {
            $result['suggestion'] = 'create_client';
        }

        return $result;
    }

    /**
     * @param  list<ClientMatch>  $matches
     * @return list<array<string, mixed>>
     */
    private function candidates(Connection $db, array $matches): array
    {
        $visits = $this->appointments->visitDigests(
            $this->ctx()->member,
            array_map(static fn (ClientMatch $m): string => $m->client->id, $matches),
            $this->ctx()->now,
        );

        return array_map(function (ClientMatch $match) use ($db, $visits): array {
            $client = $match->client;
            $visit = $visits[$client->id] ?? null;

            return array_filter([
                'c_ref' => $this->ref($db, AgentRefType::Client, $client->id),
                'name' => $client->displayName,
                'match' => $match->matchType->value,
                'pinned' => $match->pinned ?: null,
                'last_visit' => $visit?->lastVisitAt === null ? null : $this->localDate($visit->lastVisitAt),
                'last_service' => $visit === null || $visit->lastServiceNames === [] ? null : implode(' + ', $visit->lastServiceNames),
                'visits' => $client->completedVisitsCount,
                'phone_tail' => AgentText::phoneTail($client->phoneE164),
                'blacklisted' => $client->blockedAt !== null ?: null,
                'next_appointment' => $visit?->nextStartsAt === null ? null : [
                    'a_ref' => $visit->nextAppointmentId === null ? null : $this->ref($db, AgentRefType::Appointment, $visit->nextAppointmentId),
                    'date' => $this->localDate($visit->nextStartsAt),
                    'time' => $this->clock($visit->nextStartsAt),
                ],
            ], static fn (mixed $value): bool => $value !== null);
        }, $matches);
    }
}
