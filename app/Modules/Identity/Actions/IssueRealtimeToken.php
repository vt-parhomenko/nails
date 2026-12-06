<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Data\Member;
use App\Platform\Realtime\MercureTokens;
use App\Platform\Realtime\RealtimeTopics;
use App\Platform\Realtime\SubscriberToken;
use App\Platform\Realtime\TopicMatcher;

/**
 * Токен підписника realtime на 1 год (арх. 7.3, 7.7; задача 1.2.11) лише з дозволеними топіками (арх. 5.6):
 * - топік самого користувача в цьому тенанті (…/u/{user}) — ходи агента, службові події;
 * - майстри за Member::staffScope(): власник — усі майстри тенанта (URL Pattern …/s/:staff, тож і додані пізніше),
 *   майстер студії — лише свій топік (…/s/{staff}).
 *
 * Хто отримує токен, вирішує tenant.token: лише активне членство з активним майстром у неприпиненому тенанті (7.21).
 * Ізоляцію забезпечує хаб: приватне оновлення доходить лише до токена, що дозволяє його топік (арх. 5.7 п. 8).
 */
final readonly class IssueRealtimeToken
{
    public function __construct(
        private MercureTokens $tokens,
        private RealtimeTopics $topics,
    ) {}

    public function handle(Member $member): SubscriberToken
    {
        $scope = $member->staffScope();

        return $this->tokens->subscriber($member->userId, [
            TopicMatcher::exact($this->topics->user($member->tenantId, $member->userId)),
            $scope === null
                ? TopicMatcher::urlPattern($this->topics->allStaffPattern($member->tenantId))
                : TopicMatcher::exact($this->topics->staff($member->tenantId, $scope)),
        ]);
    }
}
