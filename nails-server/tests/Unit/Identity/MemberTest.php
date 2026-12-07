<?php

use App\Modules\Identity\Data\Member;
use App\Modules\Identity\Enums\MembershipRole;

/*
 * Базові правила видимості в студії (задача 1.2.9, арх. 5.6): власник — усі майстри, майстер — лише сам; майстра,
 * названого вільно (master_ref агента), майстер студії підмінити не може.
 */

function studioMember(MembershipRole $role): Member
{
    return new Member('m-1', 't-1', 'u-1', $role, 'staff-self');
}

it('lets the owner see every master and a master only themselves', function () {
    expect(studioMember(MembershipRole::Owner)->canSeeStaff('staff-other'))->toBeTrue()
        ->and(studioMember(MembershipRole::Owner)->staffScope())->toBeNull()
        ->and(studioMember(MembershipRole::Master)->canSeeStaff('staff-other'))->toBeFalse()
        ->and(studioMember(MembershipRole::Master)->canSeeStaff('staff-self'))->toBeTrue()
        ->and(studioMember(MembershipRole::Master)->staffScope())->toBe('staff-self');
});

it('takes master_ref only from the owner and substitutes their own staff for everyone else', function () {
    expect(studioMember(MembershipRole::Owner)->staffFor('staff-other'))->toBe('staff-other')
        ->and(studioMember(MembershipRole::Owner)->staffFor(null))->toBe('staff-self')
        ->and(studioMember(MembershipRole::Master)->staffFor('staff-other'))->toBe('staff-self')
        ->and(studioMember(MembershipRole::Master)->staffFor(null))->toBe('staff-self');
});
