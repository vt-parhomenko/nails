<?php

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\AnswerCard;
use App\Modules\Ai\Agent\Gaps;
use App\Modules\Ai\Agent\ToolCallLog;
use App\Modules\Clients\Support\Transliteration;

/*
 * Допоміжне агента майстра (задача 1.5.5): вільні проміжки, тексти дат і тривалостей, картка відповіді з журналу викликів
 * і транслітерація латиниці для пошуку клієнток (арх. 8.5.5, п. 1).
 */

it('subtracts breaks and busy time from the working hours', function () {
    expect(Gaps::subtract([[9, 18]], [[13, 14], [11, 12], [17, 20]]))->toBe([[9, 11], [12, 13], [14, 17]])
        ->and(Gaps::subtract([[9, 13], [14, 18]], [[8, 10]]))->toBe([[10, 13], [14, 18]])
        ->and(Gaps::normalize([[14, 18], [9, 13], [13, 14]]))->toBe([[9, 18]])
        ->and(Gaps::overlaps([9, 10], [10, 11]))->toBeFalse()
        ->and(Gaps::overlaps([9, 11], [10, 12]))->toBeTrue();
});

it('writes dates with the weekday, durations and the short client name', function () {
    expect(AgentText::date('2026-12-08'))->toBe('вт, 8 грудня')
        ->and(AgentText::date('2027-01-01', true))->toBe('Пт, 1 січня')
        ->and(AgentText::duration(45))->toBe('45 хв')
        ->and(AgentText::duration(60))->toBe('1 год')
        ->and(AgentText::duration(90))->toBe('1,5 год')
        ->and(AgentText::duration(135))->toBe('2 год 15 хв')
        ->and(AgentText::money(65000))->toBe('650')
        ->and(AgentText::money(65050))->toBe('650,50')
        ->and(AgentText::phoneTail('+380671112245'))->toBe('***45')
        ->and(AgentText::phoneTail(null))->toBeNull()
        ->and(AgentText::shortName('Марина Кравець'))->toBe('Марина К.')
        ->and(AgentText::shortName('Оля'))->toBe('Оля');
});

it('builds the answer card only from successful calls, once per identical call', function () {
    $log = new ToolCallLog;
    $block = ['type' => 'lines', 'lines' => ['10:00 · Оля'], 'fallback_text' => '10:00 · Оля'];
    $log->record('get_day', ['date' => '2026-12-08'], ['ok' => true], [$block], 'Вт, 8 грудня');
    $log->record('get_day', ['date' => '2026-12-08'], ['ok' => true], [$block], 'Вт, 8 грудня');
    $log->record('get_client', ['client_ref' => 'c9'], ['ok' => false, 'error' => 'unknown_ref'], [$block], 'x');
    $log->record('find_clients', ['query' => 'Оля'], ['ok' => true]);

    expect(AnswerCard::from($log))->toBe(['card_schema' => 1, 'kind' => 'answer', 'title' => 'Вт, 8 грудня', 'blocks' => [$block]])
        ->and(AnswerCard::from(new ToolCallLog))->toBeNull();
});

it('transliterates Latin names into Ukrainian for the client search', function (string $latin, string $cyrillic) {
    expect(Transliteration::hasLatin($latin))->toBeTrue()
        ->and(Transliteration::toCyrillic($latin))->toBe($cyrillic);
})->with([
    ['Lena', 'лена'],
    ['Olena', 'олена'],
    ['Nadia', 'надія'],
    ['Iana', 'яна'],
    ['Yulia', 'юлія'],
    ['Alyona', 'альона'],
    ['Khrystyna', 'христина'],
    ['Oksana Shevchuk', 'оксана шевчук'],
]);
