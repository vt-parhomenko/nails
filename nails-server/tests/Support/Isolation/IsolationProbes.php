<?php

namespace Tests\Support\Isolation;

use Tests\Support\Isolation\IsolationProbe as P;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/**
 * Матриця ізоляції API (арх. 5.7, п. 3 і 7; задача 1.2.8): для кожного маршруту застосунку — запити учасників
 * тенанта $self (власниця, майстриня студії) і анонімні запити до його публічних сторінок, зокрема з id тенанта
 * $other у шляху, у фільтрах і в тілі. Свої дані — 2xx або очікувана помилка; чужі id — 404 (чужий ресурс у шляху),
 * 422 (чужий id у тілі чи параметрах вибору) або 403 (чужий майстер для майстрині студії). Відповідь не має містити
 * жодної позначки $other.
 *
 * Кожен маршрут застосунку має бути тут хоча б раз: ApiIsolationTest звіряє перелік із зареєстрованими маршрутами,
 * тож новий маршрут без запиту в матриці валить збірку.
 */
final class IsolationProbes
{
    /**
     * @return list<P>
     */
    public static function between(TenantFixture $self, TenantFixture $other): array
    {
        $s = $self;
        $o = $other;
        $owner = P::OWNER;
        $master = P::MASTER;
        $anonymous = P::ANONYMOUS;
        $key = ['Idempotency-Key' => '{uuid}'];
        $stale = ['If-Match' => '1'];
        $range = 'from='.$s->day(-14).'&to='.$s->day(14);
        $week = 'from='.$s->day(0).'&to='.$s->day(4);
        $foreignAppointment = "/api/v1/appointments/{$o->ownerAppointment}";
        $foreignClient = "/api/v1/clients/{$o->client}";
        $foreignService = "/api/v1/services/{$o->manicure}";
        $foreignStaff = "/api/v1/staff/{$o->owner['staff']}";
        $public = "/api/public/v1/{$s->slug}";
        $manage = "/api/public/v1/b/{$s->manageCode}";
        $booking = [
            'staff_id' => $s->owner['staff'],
            'start' => $s->at(2, '14:00'),
            'name' => 'Ізоляція',
            'phone' => TenantFixture::localPhone(),
            'consent' => ['document_version' => '2026-12-06'],
            'src' => 'link',
            'turnstile_token' => 'XXXX.DUMMY.TOKEN.XXXX',
        ];
        $rules = [
            'min_lead_minutes' => 0, 'horizon_days' => 60, 'slot_step_minutes' => null,
            'default_buffer_before_min' => 0, 'default_buffer_after_min' => 0,
            'compaction_enabled' => false, 'compaction_slots' => 3, 'confirmation_mode' => 'auto',
            'allow_any_staff' => false, 'reminders_enabled' => true, 'reminder_time' => '18:00',
        ];

        return [
            // Вхід і вихід (лише в процесі: E2E бере готові токени фікстури).
            new P('POST api/v1/auth/token', 'login into the other tenant', $anonymous, 'POST', '/api/v1/auth/token', [
                'phone' => $s->owner['phone'], 'code' => '{login_code}', 'device_id' => 'isolation', 'device_name' => 'isolation', 'tenant_id' => $o->tenant,
            ], expect: [422], e2e: false),
            new P('POST api/v1/auth/logout', 'own logout', P::LOGOUT, 'POST', '/api/v1/auth/logout', expect: [204], e2e: false),

            new P('GET api/v1/me', 'own', $owner, 'GET', '/api/v1/me'),
            new P('GET api/v1/me', 'own', $master, 'GET', '/api/v1/me'),
            new P('POST api/v1/realtime/token', 'own topics', $owner, 'POST', '/api/v1/realtime/token', expect: [201]),
            new P('POST api/v1/realtime/token', 'own topics', $master, 'POST', '/api/v1/realtime/token', expect: [201]),

            // Записи.
            new P('GET api/v1/appointments', 'own list', $owner, 'GET', "/api/v1/appointments?{$range}"),
            new P('GET api/v1/appointments', 'own list', $master, 'GET', "/api/v1/appointments?{$range}"),
            new P('GET api/v1/appointments', 'other staff filter', $owner, 'GET', "/api/v1/appointments?{$range}&staff={$o->owner['staff']}"),
            new P('GET api/v1/appointments', 'other staff filter', $master, 'GET', "/api/v1/appointments?{$range}&staff={$o->owner['staff']}", expect: [403]),
            new P('POST api/v1/appointments', 'other client', $owner, 'POST', '/api/v1/appointments', [
                'client_id' => $o->client, 'service_id' => $s->manicure, 'start' => $s->at(3, '15:00'),
            ], $key, [422]),
            new P('POST api/v1/appointments', 'other service', $owner, 'POST', '/api/v1/appointments', [
                'client_id' => $s->client, 'service_id' => $o->manicure, 'start' => $s->at(3, '15:00'),
            ], $key, [422]),
            new P('POST api/v1/appointments', 'other addon', $owner, 'POST', '/api/v1/appointments', [
                'client_id' => $s->client, 'service_id' => $s->manicure, 'addon_ids' => [$o->design], 'start' => $s->at(3, '15:00'),
            ], $key, [422]),
            new P('POST api/v1/appointments', 'other staff', $owner, 'POST', '/api/v1/appointments', [
                'client_id' => $s->client, 'service_id' => $s->manicure, 'staff_id' => $o->owner['staff'], 'start' => $s->at(3, '15:00'),
            ], $key, [422]),
            new P('POST api/v1/appointments', 'other staff', $master, 'POST', '/api/v1/appointments', [
                'client' => ['name' => 'Ізоляція'], 'service_id' => $s->manicure, 'staff_id' => $o->owner['staff'], 'start' => $s->at(3, '15:00'),
            ], $key, [403]),
            // Перетин зі своїм записом: 409 з точки збереження посеред транзакції (виняток не має лишити контекст).
            new P('POST api/v1/appointments', 'own overlap', $owner, 'POST', '/api/v1/appointments', [
                'client_id' => $s->client, 'service_id' => $s->manicure, 'start' => $s->at(1, '10:00'),
            ], $key, [409]),
            new P('GET api/v1/appointments/{}', 'own', $owner, 'GET', "/api/v1/appointments/{$s->ownerAppointment}"),
            new P('GET api/v1/appointments/{}', 'other', $owner, 'GET', $foreignAppointment, expect: [404]),
            new P('GET api/v1/appointments/{}', 'other', $master, 'GET', $foreignAppointment, expect: [404]),
            new P('PATCH api/v1/appointments/{}', 'other', $owner, 'PATCH', $foreignAppointment, ['staff_note' => 'x'], $stale, [404]),
            new P('POST api/v1/appointments/{}/confirm', 'other', $owner, 'POST', "{$foreignAppointment}/confirm", expect: [404]),
            new P('POST api/v1/appointments/{}/decline', 'other', $owner, 'POST', "{$foreignAppointment}/decline", expect: [404]),
            new P('POST api/v1/appointments/{}/cancel', 'other', $owner, 'POST', "{$foreignAppointment}/cancel", ['reason' => 'other'], expect: [404]),
            new P('POST api/v1/appointments/{}/complete', 'other', $owner, 'POST', "/api/v1/appointments/{$o->completedAppointment}/complete", expect: [404]),
            new P('POST api/v1/appointments/{}/no-show', 'other', $owner, 'POST', "{$foreignAppointment}/no-show", expect: [404]),
            new P('POST api/v1/appointments/{}/reschedule', 'other', $owner, 'POST', "{$foreignAppointment}/reschedule", ['start' => $s->at(3, '16:00')], expect: [404]),
            new P('POST api/v1/appointments/{}/reschedule', 'own to other staff', $owner, 'POST', "/api/v1/appointments/{$s->ownerAppointment}/reschedule", [
                'start' => $s->at(3, '16:00'), 'staff_id' => $o->owner['staff'],
            ], expect: [422]),

            // Календар, вікна, статистика.
            new P('GET api/v1/calendar', 'own', $owner, 'GET', "/api/v1/calendar?{$range}"),
            new P('GET api/v1/calendar', 'own', $master, 'GET', "/api/v1/calendar?{$range}"),
            new P('GET api/v1/calendar', 'other staff', $owner, 'GET', "/api/v1/calendar?{$range}&staff={$o->owner['staff']}"),
            new P('GET api/v1/calendar', 'other staff', $master, 'GET', "/api/v1/calendar?{$range}&staff={$o->owner['staff']}", expect: [403]),
            new P('GET api/v1/calendar/slots', 'own', $owner, 'GET', "/api/v1/calendar/slots?{$week}"),
            new P('GET api/v1/calendar/slots', 'own', $master, 'GET', "/api/v1/calendar/slots?{$week}"),
            new P('GET api/v1/calendar/slots', 'own service', $owner, 'GET', "/api/v1/calendar/slots?{$week}&service={$s->manicure}&addons[]={$s->design}"),
            new P('GET api/v1/calendar/slots', 'other staff', $owner, 'GET', "/api/v1/calendar/slots?{$week}&staff={$o->owner['staff']}"),
            new P('GET api/v1/calendar/slots', 'other staff', $master, 'GET', "/api/v1/calendar/slots?{$week}&staff={$o->owner['staff']}", expect: [403]),
            new P('GET api/v1/calendar/slots', 'other service', $owner, 'GET', "/api/v1/calendar/slots?{$week}&service={$o->manicure}", expect: [422]),
            new P('GET api/v1/calendar/slots', 'other addon', $master, 'GET', "/api/v1/calendar/slots?{$week}&service={$s->manicure}&addons[]={$o->design}", expect: [422]),
            new P('GET api/v1/availability', 'own', $owner, 'GET', "/api/v1/availability?service={$s->manicure}&{$week}"),
            new P('GET api/v1/availability', 'own any staff', $owner, 'GET', "/api/v1/availability?service={$s->manicure}&{$week}&staff=any"),
            new P('GET api/v1/availability', 'other service', $owner, 'GET', "/api/v1/availability?service={$o->manicure}&{$week}", expect: [422]),
            new P('GET api/v1/availability', 'other staff', $owner, 'GET', "/api/v1/availability?service={$s->manicure}&{$week}&staff={$o->owner['staff']}", expect: [422]),
            new P('GET api/v1/availability', 'other staff', $master, 'GET', "/api/v1/availability?service={$s->manicure}&{$week}&staff={$o->owner['staff']}", expect: [403]),
            new P('GET api/v1/availability', 'own appointment excluded', $owner, 'GET', "/api/v1/availability?service={$s->manicure}&{$week}&exclude_appointment_id={$s->ownerAppointment}"),
            new P('GET api/v1/availability', 'other appointment excluded', $owner, 'GET', "/api/v1/availability?service={$s->manicure}&{$week}&exclude_appointment_id={$o->ownerAppointment}", expect: [422]),
            new P('GET api/v1/availability', 'other appointment excluded', $master, 'GET', "/api/v1/availability?service={$s->manicure}&{$week}&exclude_appointment_id={$o->masterAppointment}", expect: [422]),
            new P('GET api/v1/stats/summary', 'own', $owner, 'GET', "/api/v1/stats/summary?{$range}"),
            new P('GET api/v1/stats/summary', 'own', $master, 'GET', "/api/v1/stats/summary?{$range}"),
            new P('GET api/v1/stats/summary', 'other staff', $owner, 'GET', "/api/v1/stats/summary?{$range}&staff={$o->owner['staff']}", expect: [422]),
            new P('GET api/v1/stats/summary', 'other staff', $master, 'GET', "/api/v1/stats/summary?{$range}&staff={$o->owner['staff']}", expect: [403]),

            // Тенант.
            new P('GET api/v1/tenant', 'own', $owner, 'GET', '/api/v1/tenant'),
            new P('GET api/v1/tenant', 'own', $master, 'GET', '/api/v1/tenant'),
            new P('PATCH api/v1/tenant', 'stale version', $owner, 'PATCH', '/api/v1/tenant', ['city' => 'Київ'], ['If-Match' => '999999'], [412]),
            new P('GET api/v1/tenant/share', 'own', $owner, 'GET', '/api/v1/tenant/share'),
            // Кредити (1.5.1): спільні на тенант, лише відсотки.
            new P('GET api/v1/usage', 'own', $owner, 'GET', '/api/v1/usage'),
            new P('GET api/v1/usage', 'own', $master, 'GET', '/api/v1/usage'),
            new P('GET api/v1/agent/vocabulary', 'own', $owner, 'GET', '/api/v1/agent/vocabulary'),
            new P('GET api/v1/agent/vocabulary', 'own', $master, 'GET', '/api/v1/agent/vocabulary'),

            // Агент майстра (1.5.5): хід бачить і скасовує лише той, хто його почав; запис, клієнт і майстер контексту
            // екрана — лише видимі учаснику (чужі — 422). У процесі хід виконує заглушка AI, в E2E — сервер без ключа
            // OpenRouter (хід завершується ai_unavailable).
            new P('POST api/v1/agent/turns', 'own text command', $owner, 'POST', '/api/v1/agent/turns', [
                'client_turn_id' => '{uuid}', 'input' => 'text', 'text' => 'Що в мене в цей день?',
                'context' => ['screen' => 'day', 'date' => $s->day(1), 'appointment_id' => $s->ownerAppointment, 'staff_id' => $s->owner['staff']],
            ], expect: [202]),
            new P('POST api/v1/agent/turns', 'other appointment in context', $owner, 'POST', '/api/v1/agent/turns', [
                'client_turn_id' => '{uuid}', 'input' => 'text', 'text' => 'Що з цим записом?', 'context' => ['appointment_id' => $o->ownerAppointment],
            ], expect: [422]),
            new P('POST api/v1/agent/turns', 'other client in context', $master, 'POST', '/api/v1/agent/turns', [
                'client_turn_id' => '{uuid}', 'input' => 'text', 'text' => 'Коли вона була?', 'context' => ['client_id' => $o->client],
            ], expect: [422]),
            new P('POST api/v1/agent/turns', 'other staff in context', $owner, 'POST', '/api/v1/agent/turns', [
                'client_turn_id' => '{uuid}', 'input' => 'text', 'text' => 'Що в неї завтра?', 'context' => ['staff_id' => $o->owner['staff']],
            ], expect: [422]),
            new P('GET api/v1/agent/turns/{}', 'own', $owner, 'GET', "/api/v1/agent/turns/{$s->agentTurn}"),
            new P('GET api/v1/agent/turns/{}', 'other', $owner, 'GET', "/api/v1/agent/turns/{$o->agentTurn}", expect: [404]),
            new P('GET api/v1/agent/turns/{}', 'owner turn by the master', $master, 'GET', "/api/v1/agent/turns/{$s->agentTurn}", expect: [404]),
            new P('POST api/v1/agent/turns/{}/cancel', 'own finished', $owner, 'POST', "/api/v1/agent/turns/{$s->agentTurn}/cancel"),
            new P('POST api/v1/agent/turns/{}/cancel', 'other', $owner, 'POST', "/api/v1/agent/turns/{$o->agentTurn}/cancel", expect: [404]),

            // План дій агента (1.5.6): план бачить і змінює лише той, хто його отримав; план фікстури виконано й відкочено,
            // тож свої зміни — 409 (plan_stale, undo_conflict), чужі — 404.
            new P('GET api/v1/agent/plans/{}', 'own', $owner, 'GET', "/api/v1/agent/plans/{$s->agentPlan}"),
            new P('GET api/v1/agent/plans/{}', 'other', $owner, 'GET', "/api/v1/agent/plans/{$o->agentPlan}", expect: [404]),
            new P('GET api/v1/agent/plans/{}', 'owner plan by the master', $master, 'GET', "/api/v1/agent/plans/{$s->agentPlan}", expect: [404]),
            new P('PATCH api/v1/agent/plans/{}/items/{}', 'own executed', $owner, 'PATCH', "/api/v1/agent/plans/{$s->agentPlan}/items/1", ['toggle' => ['key' => 'enabled', 'value' => false]], ['If-Match' => '2'], [409]),
            new P('PATCH api/v1/agent/plans/{}/items/{}', 'other', $owner, 'PATCH', "/api/v1/agent/plans/{$o->agentPlan}/items/1", ['toggle' => ['key' => 'enabled', 'value' => false]], ['If-Match' => '2'], [404]),
            new P('POST api/v1/agent/plans/{}/confirm', 'own executed', $owner, 'POST', "/api/v1/agent/plans/{$s->agentPlan}/confirm", ['version' => 2], $key, [409]),
            new P('POST api/v1/agent/plans/{}/confirm', 'other', $owner, 'POST', "/api/v1/agent/plans/{$o->agentPlan}/confirm", ['version' => 2], $key, [404]),
            new P('POST api/v1/agent/plans/{}/reject', 'own executed', $owner, 'POST', "/api/v1/agent/plans/{$s->agentPlan}/reject", expect: [409]),
            new P('POST api/v1/agent/plans/{}/reject', 'other', $owner, 'POST', "/api/v1/agent/plans/{$o->agentPlan}/reject", expect: [404]),
            new P('POST api/v1/agent/plans/{}/undo', 'own reverted', $owner, 'POST', "/api/v1/agent/plans/{$s->agentPlan}/undo", expect: [409]),
            new P('POST api/v1/agent/plans/{}/undo', 'other', $owner, 'POST', "/api/v1/agent/plans/{$o->agentPlan}/undo", expect: [404]),
            new P('PATCH api/v1/tenant', 'slug of the other tenant', $owner, 'PATCH', '/api/v1/tenant', ['slug' => $o->slug], ['If-Match' => '2'], [412, 422]),

            // Журнал дій (1.6.6): власниця бачить усі дії свого тенанта, майстриня — лише свої; чужий майстер у фільтрі —
            // 422 (власниця) чи 403 (майстриня), чужий план — 422; відповідь не повторює чужий id.
            new P('GET api/v1/action-log', 'own', $owner, 'GET', '/api/v1/action-log?per_page=100'),
            new P('GET api/v1/action-log', 'own', $master, 'GET', '/api/v1/action-log'),
            new P('GET api/v1/action-log', 'own plan', $owner, 'GET', "/api/v1/action-log?plan={$s->agentPlan}"),
            new P('GET api/v1/action-log', 'own staff, assistant and clients', $owner, 'GET', "/api/v1/action-log?staff={$s->owner['staff']}&actor[]=assistant&actor[]=client"),
            new P('GET api/v1/action-log', 'other plan', $owner, 'GET', "/api/v1/action-log?plan={$o->agentPlan}", expect: [422]),
            new P('GET api/v1/action-log', 'owner plan by the master', $master, 'GET', "/api/v1/action-log?plan={$s->agentPlan}", expect: [422]),
            new P('GET api/v1/action-log', 'other staff', $owner, 'GET', "/api/v1/action-log?staff={$o->owner['staff']}", expect: [422]),
            new P('GET api/v1/action-log', 'other staff', $master, 'GET', "/api/v1/action-log?staff={$o->owner['staff']}", expect: [403]),

            // Лендінг і портфоліо.
            new P('GET api/v1/tenant/landing', 'own', $owner, 'GET', '/api/v1/tenant/landing'),
            new P('GET api/v1/tenant/landing', 'own', $master, 'GET', '/api/v1/tenant/landing'),
            new P('PUT api/v1/tenant/landing', 'own', $owner, 'PUT', '/api/v1/tenant/landing', TenantFixture::landing($s->manicure)),
            new P('PUT api/v1/tenant/landing', 'other service', $owner, 'PUT', '/api/v1/tenant/landing', TenantFixture::landing($o->manicure), expect: [422]),
            new P('PUT api/v1/tenant/landing', 'own', $master, 'PUT', '/api/v1/tenant/landing', TenantFixture::landing($s->manicure), expect: [403]),
            new P('POST api/v1/tenant/landing/publish', 'own', $owner, 'POST', '/api/v1/tenant/landing/publish'),
            new P('POST api/v1/tenant/landing/photos/{}', 'without a file', $owner, 'POST', '/api/v1/tenant/landing/photos/avatar', expect: [422]),
            new P('DELETE api/v1/tenant/landing/photos/{}', 'own', $owner, 'DELETE', '/api/v1/tenant/landing/photos/avatar'),
            new P('GET api/v1/portfolio', 'own', $owner, 'GET', '/api/v1/portfolio'),
            new P('GET api/v1/portfolio', 'own', $master, 'GET', '/api/v1/portfolio'),
            new P('POST api/v1/portfolio', 'other staff, without a file', $owner, 'POST', '/api/v1/portfolio', ['staff_id' => $o->owner['staff']], expect: [422]),
            new P('PUT api/v1/portfolio/order', 'other item', $owner, 'PUT', '/api/v1/portfolio/order', ['ids' => [$s->portfolioItem, $o->portfolioItem]], expect: [422]),
            new P('PUT api/v1/portfolio/order', 'own', $owner, 'PUT', '/api/v1/portfolio/order', ['ids' => [$s->portfolioItem]]),
            new P('PATCH api/v1/portfolio/{}', 'other', $owner, 'PATCH', "/api/v1/portfolio/{$o->portfolioItem}", ['caption' => 'x'], $stale, [404]),
            new P('PATCH api/v1/portfolio/{}', 'own with other service', $owner, 'PATCH', "/api/v1/portfolio/{$s->portfolioItem}", ['service_id' => $o->manicure], $stale, [422]),
            new P('DELETE api/v1/portfolio/{}', 'other', $owner, 'DELETE', "/api/v1/portfolio/{$o->portfolioItem}", expect: [404]),
            new P('GET api/v1/catalog/services', 'global catalog', $owner, 'GET', '/api/v1/catalog/services'),

            // Правила запису.
            new P('GET api/v1/booking-rules', 'own', $owner, 'GET', '/api/v1/booking-rules'),
            new P('PUT api/v1/booking-rules', 'own', $owner, 'PUT', '/api/v1/booking-rules', $rules),
            new P('GET api/v1/booking-rules/periods', 'own', $owner, 'GET', '/api/v1/booking-rules/periods'),
            // Повтор у E2E перетинає створений період — 422.
            new P('POST api/v1/booking-rules/periods', 'own', $owner, 'POST', '/api/v1/booking-rules/periods', [
                'date_from' => $s->day(56), 'date_to' => $s->day(57), 'confirmation_mode' => 'manual',
            ], expect: [201, 422]),
            new P('PATCH api/v1/booking-rules/periods/{}', 'other', $owner, 'PATCH', "/api/v1/booking-rules/periods/{$o->period}", ['horizon_days' => 7], $stale, [404]),
            new P('DELETE api/v1/booking-rules/periods/{}', 'other', $owner, 'DELETE', "/api/v1/booking-rules/periods/{$o->period}", expect: [404]),

            // Клієнти.
            new P('GET api/v1/clients', 'own list', $owner, 'GET', '/api/v1/clients'),
            new P('GET api/v1/clients', 'own list', $master, 'GET', '/api/v1/clients'),
            new P('GET api/v1/clients', 'search by the same name', $owner, 'GET', '/api/v1/clients?q='.rawurlencode('Ірина')),
            new P('GET api/v1/clients', 'search by alias', $owner, 'GET', '/api/v1/clients?q='.rawurlencode('іра')),
            new P('GET api/v1/clients', 'search by digits of the other phone', $owner, 'GET', '/api/v1/clients?q='.substr(self::phoneOf($o->client), -7)),
            new P('POST api/v1/clients', 'own', $owner, 'POST', '/api/v1/clients', ['display_name' => 'Ізоляція'], expect: [201]),
            new P('POST api/v1/clients/merge', 'other into own', $owner, 'POST', '/api/v1/clients/merge', ['from_client_id' => $o->client, 'into_client_id' => $s->apiClient], expect: [404]),
            new P('POST api/v1/clients/merge', 'own into other', $owner, 'POST', '/api/v1/clients/merge', ['from_client_id' => $s->apiClient, 'into_client_id' => $o->client], expect: [404]),
            new P('GET api/v1/clients/{}', 'own', $owner, 'GET', "/api/v1/clients/{$s->client}"),
            new P('GET api/v1/clients/{}', 'other', $owner, 'GET', $foreignClient, expect: [404]),
            new P('GET api/v1/clients/{}', 'other', $master, 'GET', $foreignClient, expect: [404]),
            new P('PATCH api/v1/clients/{}', 'other', $owner, 'PATCH', $foreignClient, ['notes' => 'x'], $stale, [404]),
            new P('POST api/v1/clients/{}/block', 'other', $owner, 'POST', "{$foreignClient}/block", expect: [404]),
            new P('POST api/v1/clients/{}/unblock', 'other', $owner, 'POST', "{$foreignClient}/unblock", expect: [404]),
            new P('GET api/v1/clients/{}/history', 'other', $owner, 'GET', "{$foreignClient}/history", expect: [404]),
            new P('GET api/v1/clients/{}/history', 'own', $owner, 'GET', "/api/v1/clients/{$s->client}/history"),
            new P('POST api/v1/client-merges/{}/revert', 'other', $owner, 'POST', "/api/v1/client-merges/{$o->merge}/revert", expect: [404]),
            // Ідентичності каналів (2.1.1): чужа ідентичність — 404, чужий клієнт у тілі — 422.
            new P('POST api/v1/channel-identities/{}/link', 'other identity', $owner, 'POST', "/api/v1/channel-identities/{$o->channelIdentity}/link", ['client_id' => $s->client], expect: [404]),
            new P('POST api/v1/channel-identities/{}/link', 'own identity to other client', $owner, 'POST', "/api/v1/channel-identities/{$s->channelIdentity}/link", ['client_id' => $o->client], expect: [422]),
            new P('POST api/v1/channel-identities/{}/link', 'own', $master, 'POST', "/api/v1/channel-identities/{$s->channelIdentity}/link", ['client_id' => $s->client], expect: [403]),
            new P('POST api/v1/channel-identities/{}/unlink', 'other identity', $owner, 'POST', "/api/v1/channel-identities/{$o->channelIdentity}/unlink", expect: [404]),
            new P('POST api/v1/channel-identities/{}/unlink', 'own', $owner, 'POST', "/api/v1/channel-identities/{$s->channelIdentity}/unlink"),
            new P('POST api/v1/channel-identities/{}/link', 'own again', $owner, 'POST', "/api/v1/channel-identities/{$s->channelIdentity}/link", ['client_id' => $s->client]),
            // Скринька розмов (2.1.3): чужа розмова — 404, розмова клієнтки власниці для майстрині — теж 404; чужий
            // майстер у фільтрі — 422 (власниця) чи 403 (майстриня). Відповідь у розмові в E2E без драйвера telegram — 422
            // channel_unavailable.
            new P('GET api/v1/conversations', 'own', $owner, 'GET', '/api/v1/conversations'),
            new P('GET api/v1/conversations', 'own', $master, 'GET', '/api/v1/conversations?filter=attention'),
            new P('GET api/v1/conversations', 'own staff', $owner, 'GET', "/api/v1/conversations?staff={$s->master['staff']}"),
            new P('GET api/v1/conversations', 'other staff', $owner, 'GET', "/api/v1/conversations?staff={$o->owner['staff']}", expect: [422]),
            new P('GET api/v1/conversations', 'other staff', $master, 'GET', "/api/v1/conversations?staff={$o->owner['staff']}", expect: [403]),
            new P('GET api/v1/conversations/summary', 'own', $owner, 'GET', '/api/v1/conversations/summary'),
            new P('GET api/v1/conversations/summary', 'own', $master, 'GET', '/api/v1/conversations/summary'),
            new P('GET api/v1/conversations/{}', 'own', $owner, 'GET', "/api/v1/conversations/{$s->conversation}"),
            new P('GET api/v1/conversations/{}', 'other', $owner, 'GET', "/api/v1/conversations/{$o->conversation}", expect: [404]),
            new P('GET api/v1/conversations/{}', 'owner client by the master', $master, 'GET', "/api/v1/conversations/{$s->conversation}", expect: [404]),
            new P('GET api/v1/conversations/{}/messages', 'own', $owner, 'GET', "/api/v1/conversations/{$s->conversation}/messages"),
            new P('GET api/v1/conversations/{}/messages', 'other', $owner, 'GET', "/api/v1/conversations/{$o->conversation}/messages", expect: [404]),
            new P('POST api/v1/conversations/{}/messages', 'own', $owner, 'POST', "/api/v1/conversations/{$s->conversation}/messages", ['text' => 'Ізоляція'], $key, [201, 422]),
            new P('POST api/v1/conversations/{}/messages', 'other', $owner, 'POST', "/api/v1/conversations/{$o->conversation}/messages", ['text' => 'Ізоляція'], $key, [404]),
            new P('POST api/v1/conversations/{}/messages', 'owner client by the master', $master, 'POST', "/api/v1/conversations/{$s->conversation}/messages", ['text' => 'Ізоляція'], $key, [404]),
            new P('PUT api/v1/conversations/{}/ai-state', 'own', $owner, 'PUT', "/api/v1/conversations/{$s->conversation}/ai-state", ['state' => 'human_active', 'pin_human' => true]),
            new P('PUT api/v1/conversations/{}/ai-state', 'other', $owner, 'PUT', "/api/v1/conversations/{$o->conversation}/ai-state", ['state' => 'ai_active'], expect: [404]),
            new P('POST api/v1/conversations/{}/read', 'own', $owner, 'POST', "/api/v1/conversations/{$s->conversation}/read"),
            new P('POST api/v1/conversations/{}/read', 'other', $owner, 'POST', "/api/v1/conversations/{$o->conversation}/read", expect: [404]),
            new P('POST api/v1/conversations/{}/read', 'owner client by the master', $master, 'POST', "/api/v1/conversations/{$s->conversation}/read", expect: [404]),

            // Вебхук каналу (2.1.1): секрет іншого тенанта не підходить (401); у E2E драйвера telegram немає — 404.
            new P('POST webhooks/{}/{}', 'other account with own secret', $anonymous, 'POST', "/webhooks/telegram/{$o->channelAccount}", Channels::from(7770001, 'text', 990001), ['X-Telegram-Bot-Api-Secret-Token' => 'not-'.Channels::SECRET], [401, 404]),
            new P('POST webhooks/{}/{}', 'own account', $anonymous, 'POST', "/webhooks/telegram/{$s->channelAccount}", Channels::from(7770001, 'text', 990002), ['X-Telegram-Bot-Api-Secret-Token' => Channels::SECRET], e2e: false),

            // Послуги.
            new P('GET api/v1/services', 'own', $owner, 'GET', '/api/v1/services'),
            new P('POST api/v1/services', 'own', $owner, 'POST', '/api/v1/services', ['name' => 'Ізоляція', 'duration_min' => 30, 'price_amount' => 1000], expect: [201]),
            new P('GET api/v1/services/{}', 'other', $owner, 'GET', $foreignService, expect: [404]),
            new P('PATCH api/v1/services/{}', 'other', $owner, 'PATCH', $foreignService, ['name' => 'x'], $stale, [404]),
            new P('DELETE api/v1/services/{}', 'other', $owner, 'DELETE', $foreignService, expect: [404]),
            new P('PUT api/v1/services/{}/combo-items', 'other combo', $owner, 'PUT', "/api/v1/services/{$o->combo}/combo-items", ['combo_item_ids' => [$s->manicure, $s->pedicure]], expect: [404]),
            new P('PUT api/v1/services/{}/combo-items', 'other item', $owner, 'PUT', "/api/v1/services/{$s->combo}/combo-items", ['combo_item_ids' => [$o->manicure, $s->pedicure]], expect: [422]),
            new P('PUT api/v1/services/{}/addons', 'other service', $owner, 'PUT', "{$foreignService}/addons", ['addon_ids' => []], expect: [404]),
            new P('PUT api/v1/services/{}/addons', 'other addon', $owner, 'PUT', "/api/v1/services/{$s->manicure}/addons", ['addon_ids' => [$o->design]], expect: [422]),
            new P('PUT api/v1/services/{}/aliases', 'other', $owner, 'PUT', "{$foreignService}/aliases", ['aliases' => ['x']], expect: [404]),

            // Персонал, послуги майстра, розклад.
            new P('GET api/v1/staff', 'own', $owner, 'GET', '/api/v1/staff'),
            new P('GET api/v1/staff', 'own', $master, 'GET', '/api/v1/staff'),
            new P('PATCH api/v1/staff/{}', 'other', $owner, 'PATCH', $foreignStaff, ['display_name' => 'x'], $stale, [404]),
            new P('GET api/v1/staff/{}/services', 'own', $owner, 'GET', "/api/v1/staff/{$s->master['staff']}/services"),
            new P('GET api/v1/staff/{}/services', 'other', $owner, 'GET', "{$foreignStaff}/services", expect: [404]),
            new P('PUT api/v1/staff/{}/services', 'other staff', $owner, 'PUT', "{$foreignStaff}/services", ['services' => []], expect: [404]),
            new P('PUT api/v1/staff/{}/services', 'other service', $owner, 'PUT', "/api/v1/staff/{$s->master['staff']}/services", ['services' => [['service_id' => $o->manicure]]], expect: [422]),
            new P('GET api/v1/staff/{}/schedule/templates', 'other', $owner, 'GET', "{$foreignStaff}/schedule/templates", expect: [404]),
            new P('PUT api/v1/staff/{}/schedule/templates', 'other', $owner, 'PUT', "{$foreignStaff}/schedule/templates", ['intervals' => []], expect: [404]),
            new P('GET api/v1/staff/{}/schedule/exceptions', 'own', $owner, 'GET', "/api/v1/staff/{$s->owner['staff']}/schedule/exceptions?{$range}"),
            new P('GET api/v1/staff/{}/schedule/exceptions', 'other', $owner, 'GET', "{$foreignStaff}/schedule/exceptions?{$range}", expect: [404]),
            new P('POST api/v1/staff/{}/schedule/exceptions', 'other', $owner, 'POST', "{$foreignStaff}/schedule/exceptions", ['date_from' => $s->day(4), 'mode' => 'day_off'], expect: [404]),
            new P('PATCH api/v1/staff/{}/schedule/exceptions/{}', 'other exception of own staff', $owner, 'PATCH', "/api/v1/staff/{$s->owner['staff']}/schedule/exceptions/{$o->exception}", ['note' => 'x'], $stale, [404]),
            new P('PATCH api/v1/staff/{}/schedule/exceptions/{}', 'other', $owner, 'PATCH', "{$foreignStaff}/schedule/exceptions/{$o->exception}", ['note' => 'x'], $stale, [404]),
            new P('DELETE api/v1/staff/{}/schedule/exceptions/{}', 'other', $owner, 'DELETE', "/api/v1/staff/{$s->owner['staff']}/schedule/exceptions/{$o->exception}", expect: [404]),

            // Публічний API й сторінка запису тенанта $self.
            new P('GET api/public/v1/{}/availability/days', 'own', $anonymous, 'GET', "{$public}/availability/days?service={$s->manicure}&staff={$s->owner['staff']}&{$week}"),
            new P('GET api/public/v1/{}/availability/days', 'other service', $anonymous, 'GET', "{$public}/availability/days?service={$o->manicure}&staff={$s->owner['staff']}&{$week}", expect: [422]),
            new P('GET api/public/v1/{}/availability/days', 'other staff', $anonymous, 'GET', "{$public}/availability/days?service={$s->manicure}&staff={$o->owner['staff']}&{$week}", expect: [422]),
            new P('GET api/public/v1/{}/availability/slots', 'own', $anonymous, 'GET', "{$public}/availability/slots?service={$s->manicure}&staff={$s->owner['staff']}&date={$s->day(1)}"),
            new P('GET api/public/v1/{}/availability/slots', 'other service', $anonymous, 'GET', "{$public}/availability/slots?service={$o->manicure}&staff={$s->owner['staff']}&date={$s->day(1)}", expect: [422]),
            new P('GET api/public/v1/{}/consent', 'own', $anonymous, 'GET', "{$public}/consent"),
            new P('POST api/public/v1/{}/bookings', 'other service', $anonymous, 'POST', "{$public}/bookings", ['service_id' => $o->manicure] + $booking, $key, [422]),
            new P('GET {}/book', 'own page', $anonymous, 'GET', "/{$s->slug}/book", html: true),
            new P('GET {}', 'own landing', $anonymous, 'GET', "/{$s->slug}", html: true),
            new P('GET {}', 'own old slug', $anonymous, 'GET', "/{$s->slug}-was", expect: [301], html: true),
            new P('GET sitemap.xml', 'global sitemap', $anonymous, 'GET', '/sitemap.xml', html: true),
            new P('GET robots.txt', 'global robots', $anonymous, 'GET', '/robots.txt', html: true),

            // Керування записом за посиланням (задача 1.3.3): тенант і запис визначає сам код. Скасування й перенесення
            // в E2E йдуть у перемішаному порядку, тож після скасування перенесення — 422.
            new P('GET b/{}', 'own manage page', $anonymous, 'GET', "/b/{$s->manageCode}", html: true),
            new P('GET api/public/v1/b/{}', 'own', $anonymous, 'GET', $manage),
            new P('GET api/public/v1/b/{}/days', 'own', $anonymous, 'GET', "{$manage}/days?{$week}"),
            new P('GET api/public/v1/b/{}/slots', 'own', $anonymous, 'GET', "{$manage}/slots?date={$s->day(2)}"),
            new P('POST api/public/v1/b/{}/reschedule', 'same time', $anonymous, 'POST', "{$manage}/reschedule", ['start' => $s->at(2, '12:00')], expect: [200, 422]),
            new P('POST api/public/v1/b/{}/cancel', 'own', $anonymous, 'POST', "{$manage}/cancel", expect: [200, 422]),
        ];
    }

    private static function phoneOf(string $clientId): string
    {
        return (string) Seed::db()->table('clients')->where('id', $clientId)->value('phone_e164');
    }
}
