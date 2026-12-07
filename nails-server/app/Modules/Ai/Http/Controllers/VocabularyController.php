<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Data\Vocabulary;
use App\Modules\Ai\Http\Resources\VocabularyResource;
use App\Modules\Ai\Support\VocabularyBuilder;
use App\Modules\Identity\Contracts\MemberDirectory;
use Dedoc\Scramble\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * GET /api/v1/agent/vocabulary (арх. 7.4, 8.3; задача 1.5.3): словник підказок розпізнавання мовлення учасника — той
 * самий, що сервер передає моделям STT як keyterms. Застосунок бере перші 100 для вбудованого розпізнавання Android.
 */
#[Group('Agent')]
final class VocabularyController
{
    /**
     * Словник розпізнавання мовлення.
     *
     * Імена клієнтів, розмовні назви, послуги й доменні слова, які сервер підказує моделі розпізнавання мовлення, у порядку
     * важливості. Майстер студії отримує лише своїх клієнтів (тих, у кого є запис до нього чи кого він створив),
     * власниця — усіх. Список оновлюється після змін клієнтів, послуг і записів; застосунок може кешувати його до
     * наступного відкриття голосового шару. Вбудованому розпізнаванню Android (`EXTRA_BIASING_STRINGS`) — перші 100.
     */
    public function __invoke(MemberDirectory $members, VocabularyBuilder $vocabulary): VocabularyResource
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        return new VocabularyResource(new Vocabulary($vocabulary->for($member)));
    }
}
