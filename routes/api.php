<?php

use App\Modules\Ai\Http\Controllers\ActionLogController;
use App\Modules\Ai\Http\Controllers\AgentPlanController;
use App\Modules\Ai\Http\Controllers\AgentTurnController;
use App\Modules\Ai\Http\Controllers\VocabularyController;
use App\Modules\Billing\Http\Controllers\UsageController;
use App\Modules\Booking\Http\Controllers\AppointmentActionController;
use App\Modules\Booking\Http\Controllers\AppointmentController;
use App\Modules\Booking\Http\Controllers\ClientHistoryController;
use App\Modules\Booking\Http\Controllers\ManageAppointmentController;
use App\Modules\Booking\Http\Controllers\PublicBookingController;
use App\Modules\Booking\Support\ManageCode;
use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Modules\Catalog\Http\Controllers\ServiceController;
use App\Modules\Catalog\Http\Controllers\StaffServiceController;
use App\Modules\Clients\Http\Controllers\ChannelIdentityController;
use App\Modules\Clients\Http\Controllers\ClientController;
use App\Modules\Clients\Http\Controllers\ClientMergeController;
use App\Modules\Clients\Http\Controllers\PublicConsentController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\Http\Controllers\RealtimeTokenController;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Messaging\Actions\SendStaffReply;
use App\Modules\Messaging\Http\Controllers\ConversationController;
use App\Modules\Messaging\Http\Controllers\ConversationMessageController;
use App\Modules\Reporting\Http\Controllers\StatsSummaryController;
use App\Modules\Scheduling\Http\Controllers\BookingRulesController;
use App\Modules\Scheduling\Http\Controllers\BookingRulesPeriodController;
use App\Modules\Scheduling\Http\Controllers\CalendarController;
use App\Modules\Scheduling\Http\Controllers\CalendarSlotsController;
use App\Modules\Scheduling\Http\Controllers\PublicAvailabilityController;
use App\Modules\Scheduling\Http\Controllers\ScheduleExceptionController;
use App\Modules\Scheduling\Http\Controllers\ScheduleTemplateController;
use App\Modules\Scheduling\Http\Controllers\StaffAvailabilityController;
use App\Modules\Tenants\Http\Controllers\LandingController;
use App\Modules\Tenants\Http\Controllers\PortfolioController;
use App\Modules\Tenants\Http\Controllers\StaffController;
use App\Modules\Tenants\Http\Controllers\TenantController;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\RateLimits;
use App\Platform\Http\RoutePatterns;
use Illuminate\Support\Facades\Route;

/*
 * API (префікс /api, арх. 7). Помилки — application/problem+json (App\Platform\Http\ProblemRenderer).
 *
 * /api/v1 — API майстра (Android, Bearer-токен Sanctum з ability staff; хост api.example.ua, арх. 7.2):
 * - api.version — 426 для застарілих збірок (X-App-Version), раніше за автентифікацію;
 * - auth:sanctum + abilities:staff — лише токен майстра (клієнтський токен Mini App сюди не проходить, арх. 7.3);
 * - throttle:staff-api — 300 запитів за хвилину на токен (арх. 7.10);
 * - tenant.token — тенант із токена, активне членство й транзакція тенанта на весь запит (арх. 5.5); tenant.manual — те
 *   саме без транзакції на запит (довгі маршрути: POST /agent/turns з аудіо);
 * - idempotent:{scope} — на створенні даних з арх. 7.8 (запис майстром, відповідь у розмові, план агента);
 *   перелік закріплено тестом tests/Feature/Api/RouteConventionsTest.php;
 * - if.match — на PATCH: If-Match з версією ресурсу, інакше 428; розбіжність — 412 (арх. 7.1); if.match:optional — на
 *   діях із записом: заголовок можна не передавати, переданий перевіряється;
 * - ідентифікатори в шляху — UUID у нижньому регістрі, як їх віддає API (RoutePatterns::UUID); інше — 404.
 *
 * /api/public/v1/{slug} — публічний API сторінки запису (хост example.ua, арх. 7.5), без автентифікації й cookies:
 * - tenant.slug — тенант за slug (tenant_id_by_slug()), транзакція тенанта на весь запит; невідомий slug — 404;
 * - throttle — ліміти арх. 7.10 (App\Platform\Http\RateLimits);
 * - idempotent — обов'язковий Idempotency-Key і повтор збереженої відповіді (арх. 7.8);
 * - no.store — Cache-Control: no-store на кожній відповіді, з будь-яким методом і статусом: доступність не кешується
 *   ні в браузері, ні на edge (арх. 6.5, 11.3), а відповідь на запис несе секретний manage_url (арх. 7.13).
 *
 * /api/public/v1/b/{code} — керування записом за посиланням (арх. 7.5, 11.5; задача 1.3.3), без slug і автентифікації:
 * - secret.url — no-store, Referrer-Policy: no-referrer і noindex на будь-якій відповіді (код у шляху — секрет);
 * - throttle:public-manage — 30/хв з IP на всі адреси /b/{code} разом, до пошуку коду: перебір упирається в ліміт;
 * - tenant.manage_code — тенант і запис за кодом (appointment_by_manage_code()), транзакція тенанта на весь запит;
 *   невідомий чи прострочений код — 404.
 */

Route::prefix('v1')->middleware('api.version')->name('api.v1.')->group(function () {
    Route::post('auth/token', [AuthController::class, 'token'])
        ->middleware('throttle:'.IdentityServiceProvider::AUTH_TOKEN_LIMITER)
        ->name('auth.token');

    Route::middleware(['auth:sanctum', 'abilities:staff', 'throttle:'.RateLimits::STAFF_API])->group(function () {
        // Без tenant.token: вийти можна й тоді, коли членство вже вимкнено.
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // Нова команда агенту майстра (задача 1.5.5, арх. 8.5.1): довгий маршрут tenant.manual — аудіо до 2 MB і перевірка
        // кредитів поза транзакцією, БД короткими блоками; ідемпотентність — UNIQUE (user_id, client_turn_id) у самій
        // Action, тож без idempotent (арх. 7.8). 20 команд за хвилину на користувача (арх. 7.10).
        Route::post('agent/turns', [AgentTurnController::class, 'store'])
            ->middleware(['tenant.manual', 'throttle:'.RateLimits::AGENT_TURNS])
            ->name('agent.turns.store');

        Route::middleware('tenant.token')->group(function () {
            Route::get('me', MeController::class)->name('me');
            // JWT підписника Mercure на 1 год лише з дозволеними топіками (арх. 7.3, 7.7).
            Route::post('realtime/token', RealtimeTokenController::class)->name('realtime.token');
            Route::get('appointments', [AppointmentController::class, 'index'])->name('appointments.index');
            Route::post('appointments', [AppointmentController::class, 'store'])->middleware('idempotent:staff_appointment')->name('appointments.store');
            Route::prefix('appointments/{appointment}')->where(['appointment' => RoutePatterns::UUID])->name('appointments.')->group(function () {
                Route::get('/', [AppointmentController::class, 'show'])->name('show');
                Route::patch('/', [AppointmentController::class, 'update'])->middleware('if.match')->name('update');
                // Дії із записом: If-Match необов'язковий (перехід статусу захищає сам себе), переданий — перевіряється.
                Route::middleware('if.match:'.RequireIfMatch::OPTIONAL)->group(function () {
                    Route::post('confirm', [AppointmentActionController::class, 'confirm'])->name('confirm');
                    Route::post('decline', [AppointmentActionController::class, 'decline'])->name('decline');
                    Route::post('cancel', [AppointmentActionController::class, 'cancel'])->name('cancel');
                    Route::post('complete', [AppointmentActionController::class, 'complete'])->name('complete');
                    Route::post('no-show', [AppointmentActionController::class, 'noShow'])->name('no-show');
                    Route::post('reschedule', [AppointmentActionController::class, 'reschedule'])->name('reschedule');
                });
            });
            Route::get('calendar', CalendarController::class)->name('calendar');
            // Сітка слотів дня: вільні слоти й чи відкриті вони для клієнтів (задача 1.4.13, арх. 7.24).
            Route::get('calendar/slots', CalendarSlotsController::class)->name('calendar.slots');
            Route::get('availability', StaffAvailabilityController::class)->name('availability');
            Route::get('stats/summary', StatsSummaryController::class)->name('stats.summary');

            Route::get('tenant', [TenantController::class, 'show'])->name('tenant.show');
            Route::patch('tenant', [TenantController::class, 'update'])->middleware('if.match')->name('tenant.update');
            Route::get('tenant/share', [TenantController::class, 'share'])->name('tenant.share');
            // Кредити AI і SMS у відсотках (арх. 7.4, 8.9, задача 1.5.1).
            Route::get('usage', UsageController::class)->name('usage');
            // Словник розпізнавання мовлення (задача 1.5.3, арх. 8.3): той самий, що keyterms моделей STT.
            Route::get('agent/vocabulary', VocabularyController::class)->name('agent.vocabulary');
            // Хід агента майстра: стан і результат для відновлення після перепідключення, скасування (задача 1.5.5).
            Route::prefix('agent/turns/{turn}')->where(['turn' => RoutePatterns::UUID])->name('agent.turns.')->group(function () {
                Route::get('/', [AgentTurnController::class, 'show'])->name('show');
                Route::post('cancel', [AgentTurnController::class, 'cancel'])->name('cancel');
            });
            // План дій агента: картка, правки, підтвердження, відхилення, відкат (задача 1.5.6, арх. 8.5.4, 8.5.6).
            Route::prefix('agent/plans/{plan}')->where(['plan' => RoutePatterns::UUID])->name('agent.plans.')->group(function () {
                Route::get('/', [AgentPlanController::class, 'show'])->name('show');
                Route::patch('items/{seq}', [AgentPlanController::class, 'updateItem'])->where('seq', '[1-9][0-9]{0,2}')->middleware('if.match')->name('items.update');
                Route::post('confirm', [AgentPlanController::class, 'confirm'])->middleware('idempotent:agent_plan_confirm')->name('confirm');
                Route::post('reject', [AgentPlanController::class, 'reject'])->name('reject');
                Route::post('undo', [AgentPlanController::class, 'undo'])->name('undo');
            });
            // Журнал дій: хто, коли й що змінив, план помічника і чи можна його відкотити (задача 1.6.6, арх. 8.5.6).
            Route::get('action-log', ActionLogController::class)->name('action-log');

            // Лендінг і портфоліо (арх. 7.4, 11.7, задача 1.3.1).
            Route::get('tenant/landing', [LandingController::class, 'show'])->name('tenant.landing.show');
            Route::put('tenant/landing', [LandingController::class, 'update'])->name('tenant.landing.update');
            Route::post('tenant/landing/publish', [LandingController::class, 'publish'])->name('tenant.landing.publish');
            Route::prefix('tenant/landing/photos/{photo}')->where(['photo' => 'hero|avatar'])->name('tenant.landing.photos.')->group(function () {
                Route::post('/', [LandingController::class, 'storePhoto'])->name('store');
                Route::delete('/', [LandingController::class, 'destroyPhoto'])->name('destroy');
            });
            Route::get('portfolio', [PortfolioController::class, 'index'])->name('portfolio.index');
            Route::post('portfolio', [PortfolioController::class, 'store'])->name('portfolio.store');
            Route::put('portfolio/order', [PortfolioController::class, 'order'])->name('portfolio.order');
            Route::prefix('portfolio/{item}')->where(['item' => RoutePatterns::UUID])->name('portfolio.')->group(function () {
                Route::patch('/', [PortfolioController::class, 'update'])->middleware('if.match')->name('update');
                Route::delete('/', [PortfolioController::class, 'destroy'])->name('destroy');
            });

            Route::get('catalog/services', CatalogController::class)->name('catalog.services');

            Route::get('booking-rules', [BookingRulesController::class, 'show'])->name('booking-rules.show');
            Route::put('booking-rules', [BookingRulesController::class, 'update'])->name('booking-rules.update');
            Route::get('booking-rules/periods', [BookingRulesPeriodController::class, 'index'])->name('booking-rules.periods.index');
            Route::post('booking-rules/periods', [BookingRulesPeriodController::class, 'store'])->name('booking-rules.periods.store');
            Route::prefix('booking-rules/periods/{period}')->where(['period' => RoutePatterns::UUID])->name('booking-rules.periods.')->group(function () {
                Route::patch('/', [BookingRulesPeriodController::class, 'update'])->middleware('if.match')->name('update');
                Route::delete('/', [BookingRulesPeriodController::class, 'destroy'])->name('destroy');
            });

            Route::get('clients', [ClientController::class, 'index'])->name('clients.index');
            Route::post('clients', [ClientController::class, 'store'])->name('clients.store');
            Route::post('clients/merge', [ClientMergeController::class, 'store'])->name('clients.merge');
            Route::prefix('clients/{client}')->where(['client' => RoutePatterns::UUID])->name('clients.')->group(function () {
                Route::get('/', [ClientController::class, 'show'])->name('show');
                Route::patch('/', [ClientController::class, 'update'])->middleware('if.match')->name('update');
                Route::post('block', [ClientController::class, 'block'])->name('block');
                Route::post('unblock', [ClientController::class, 'unblock'])->name('unblock');
                Route::get('history', ClientHistoryController::class)->name('history');
            });
            Route::post('client-merges/{merge}/revert', [ClientMergeController::class, 'revert'])
                ->where(['merge' => RoutePatterns::UUID])
                ->name('client-merges.revert');
            // Ідентичності клієнтів у каналах: «Об'єднати» кандидата й роз'єднання (задача 2.1.1, арх. 4.5).
            Route::prefix('channel-identities/{identity}')->where(['identity' => RoutePatterns::UUID])->name('channel-identities.')->group(function () {
                Route::post('link', [ChannelIdentityController::class, 'link'])->name('link');
                Route::post('unlink', [ChannelIdentityController::class, 'unlink'])->name('unlink');
            });

            // Скринька розмов з клієнтками: список, лічильники, розмова, стрічка, відповідь майстра, пауза AI, прочитано
            // (задача 2.1.3, арх. 4.7, 8.6.5).
            Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
            Route::get('conversations/summary', [ConversationController::class, 'summary'])->name('conversations.summary');
            Route::prefix('conversations/{conversation}')->where(['conversation' => RoutePatterns::UUID])->name('conversations.')->group(function () {
                Route::get('/', [ConversationController::class, 'show'])->name('show');
                Route::get('messages', [ConversationMessageController::class, 'index'])->name('messages.index');
                Route::post('messages', [ConversationMessageController::class, 'store'])
                    ->middleware('idempotent:'.SendStaffReply::IDEMPOTENCY_SCOPE)
                    ->name('messages.store');
                Route::put('ai-state', [ConversationController::class, 'aiState'])->name('ai-state');
                Route::post('read', [ConversationController::class, 'read'])->name('read');
            });

            Route::get('services', [ServiceController::class, 'index'])->name('services.index');
            Route::post('services', [ServiceController::class, 'store'])->name('services.store');
            Route::prefix('services/{service}')->where(['service' => RoutePatterns::UUID])->name('services.')->group(function () {
                Route::get('/', [ServiceController::class, 'show'])->name('show');
                Route::patch('/', [ServiceController::class, 'update'])->middleware('if.match')->name('update');
                Route::delete('/', [ServiceController::class, 'destroy'])->name('destroy');
                Route::put('combo-items', [ServiceController::class, 'comboItems'])->name('combo-items');
                Route::put('addons', [ServiceController::class, 'addons'])->name('addons');
                Route::put('aliases', [ServiceController::class, 'aliases'])->name('aliases');
            });

            Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
            Route::prefix('staff/{staff}')->where(['staff' => RoutePatterns::UUID])->name('staff.')->group(function () {
                Route::patch('/', [StaffController::class, 'update'])->middleware('if.match')->name('update');
                Route::get('services', [StaffServiceController::class, 'index'])->name('services.index');
                Route::put('services', [StaffServiceController::class, 'update'])->name('services.update');

                Route::get('schedule/templates', [ScheduleTemplateController::class, 'index'])->name('schedule.templates.index');
                Route::put('schedule/templates', [ScheduleTemplateController::class, 'update'])->name('schedule.templates.update');
                Route::get('schedule/exceptions', [ScheduleExceptionController::class, 'index'])->name('schedule.exceptions.index');
                Route::post('schedule/exceptions', [ScheduleExceptionController::class, 'store'])->name('schedule.exceptions.store');
                Route::prefix('schedule/exceptions/{exception}')->where(['exception' => RoutePatterns::UUID])->name('schedule.exceptions.')->group(function () {
                    Route::patch('/', [ScheduleExceptionController::class, 'update'])->middleware('if.match')->name('update');
                    Route::delete('/', [ScheduleExceptionController::class, 'destroy'])->name('destroy');
                });
            });
        });
    });
});

Route::prefix('public/v1/b/{code}')
    ->where(['code' => ManageCode::ROUTE_PATTERN])
    ->middleware(['secret.url', 'throttle:'.RateLimits::PUBLIC_MANAGE, 'tenant.manage_code'])
    ->name('api.public.v1.manage.')
    ->group(function () {
        Route::get('/', [ManageAppointmentController::class, 'show'])->name('show');
        Route::get('days', [PublicAvailabilityController::class, 'appointmentDays'])->name('days');
        Route::get('slots', [PublicAvailabilityController::class, 'appointmentSlots'])->name('slots');
        Route::post('cancel', [ManageAppointmentController::class, 'cancel'])->name('cancel');
        Route::post('reschedule', [ManageAppointmentController::class, 'reschedule'])->name('reschedule');
    });

Route::prefix('public/v1/{slug}')->middleware(['no.store', 'tenant.slug'])->name('api.public.v1.')->group(function () {
    Route::middleware('throttle:'.RateLimits::PUBLIC_READS)->group(function () {
        Route::get('availability/days', [PublicAvailabilityController::class, 'days'])->name('availability.days');
        Route::get('availability/slots', [PublicAvailabilityController::class, 'slots'])->name('availability.slots');
        Route::get('consent', PublicConsentController::class)->name('consent');
    });

    Route::post('bookings', [PublicBookingController::class, 'store'])
        ->middleware(['throttle:'.RateLimits::PUBLIC_BOOKINGS, 'idempotent:public_booking'])
        ->name('bookings.store');
});
