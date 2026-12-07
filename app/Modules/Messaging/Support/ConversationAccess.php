<?php

namespace App\Modules\Messaging\Support;

use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use Illuminate\Database\Query\Builder;

/**
 * Хто бачить розмову (арх. 5.6; задача 2.1.3). Власниця — усі розмови тенанта, зокрема нові без клієнтки чи без записів.
 * Майстер студії — лише розмови клієнток, яких бачить у картках (VisibleToActor: створені ним і з записом до нього),
 * тож розмова без клієнтки — лише власниці. Ті самі правила — для API, сповіщень inbox.attention і realtime.
 */
final readonly class ConversationAccess
{
    public function __construct(
        private ClientDirectory $clients,
        private MemberDirectory $members,
    ) {}

    public function canSee(Member $member, ?string $clientId): bool
    {
        if ($member->isOwner()) {
            return true;
        }

        return $clientId !== null && $this->clients->visibleTo($member, $clientId) !== null;
    }

    /**
     * Обмежує запит до conversations видимими учаснику. $staffId — фільтр «розмови клієнток цього майстра» (власниці —
     * будь-якого, майстру студії — лише свій; перевіряє викликач).
     */
    public function constrain(Builder $query, Member $member, ?string $staffId): void
    {
        $scope = $staffId ?? $member->staffScope();

        if ($scope !== null) {
            $query->whereIn('conversations.client_id', $this->clients->idsVisibleToStaff($scope));
        }
    }

    /**
     * Активні учасники тенанта, що бачать розмову з цією клієнткою: адресати inbox.attention і топіки realtime.
     *
     * @return list<Member>
     */
    public function audience(string $tenantId, ?string $clientId): array
    {
        return array_values(array_filter(
            $this->members->activeMembers($tenantId),
            fn (Member $member): bool => $this->canSee($member, $clientId),
        ));
    }

    /**
     * Майстри (staff_id), у чиї топіки публікується подія розмови: власниці отримують її через шаблон усіх майстрів.
     *
     * @return list<string>
     */
    public function staffIds(string $tenantId, ?string $clientId): array
    {
        return array_values(array_unique(array_map(static fn (Member $member): string => $member->staffId, $this->audience($tenantId, $clientId))));
    }
}
