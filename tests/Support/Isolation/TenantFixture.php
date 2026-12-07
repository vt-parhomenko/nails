<?php

namespace Tests\Support\Isolation;

use App\Modules\Ai\Actions\RecordDeviceTranscript;
use App\Modules\Ai\Actions\RecordVoiceTranscript;
use App\Modules\Ai\Actions\StoreAiPayload;
use App\Modules\Ai\Actions\StoreVoiceInput;
use App\Modules\Ai\Data\NewVoiceInput;
use App\Modules\Ai\Data\Transcript;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Billing\Actions\RecordUsage;
use App\Modules\Billing\Actions\SetCreditAllowance;
use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Notifications\Actions\NotifyTenantOwners;
use App\Modules\Notifications\Data\StaffNotice;
use App\Modules\Notifications\Enums\StaffNotificationType;
use App\Modules\Tenants\Support\LandingMedia;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Media\TestPhotos;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;
use Tests\TestCase;

/**
 * Повний тенант для тестів ізоляції (арх. 5.7, задача 1.2.8): студія (власниця й майстриня), у якій кожна тенантна
 * таблиця має рядки. Основу вставляє Seed, решту створюють справжні запити API майстра й публічного API — так
 * журнали, історія записів, ключі ідемпотентності, згоди й склейка такі самі, як у роботі.
 *
 * Дати — відносно справжнього «зараз» у поясі тенанта (Europe/Kyiv): фікстуру будує й тест у процесі, й E2E проти
 * справжнього FrankenPHP, де годинник тесту не діє. Нова тенантна таблиця має отримати тут рядки: інакше впаде
 * тест TenantTablesIsolationTest («fills every tenant table»).
 */
final readonly class TenantFixture
{
    public const string TZ = 'Europe/Kyiv';

    /**
     * @param  array{tenant: string, user: string, staff: string, membership: string, phone: string}  $owner
     * @param  array{tenant: string, user: string, staff: string, membership: string, phone: string}  $master
     */
    private function __construct(
        public string $tenant,
        public string $slug,
        public string $name,
        public array $owner,
        public array $master,
        public string $ownerToken,
        public string $masterToken,
        /** Окремий токен власниці для POST /auth/logout (його відкликає сам запит). */
        public string $logoutToken,
        public string $manicure,
        public string $pedicure,
        public string $design,
        public string $combo,
        /** Живий клієнт (у нього склеєно $mergedClient), з розмовною назвою й ідентичністю каналу. */
        public string $client,
        public string $mergedClient,
        /** Клієнт, створений через POST /clients. */
        public string $apiClient,
        public string $merge,
        public string $exception,
        public string $period,
        /** Записи: майбутні підтверджені власниці й майстрині, виконаний (минулий), скасований, з публічного API. */
        public string $ownerAppointment,
        public string $masterAppointment,
        public string $completedAppointment,
        public string $cancelledAppointment,
        public string $publicAppointment,
        /** Код посилання керування записом $publicAppointment (/b/{code}, задача 1.3.3). */
        public string $manageCode,
        /** Фото портфоліо (оброблене); лендінг опубліковано з обкладинкою, slug змінено (старий — в історії). */
        public string $portfolioItem,
        /** Наступний понеділок (Y-m-d) — від нього рахуються дати запитів. */
        public string $monday,
        /** Хід агента майстра власниці (завершений, з кроками й ref сесії; задача 1.5.5). */
        public string $agentTurn,
        /** План дій агента (1.5.6): виконаний і відкочений (є й план відкату). */
        public string $agentPlan,
        /** Бот Telegram тенанта (2.1.1): секрет вебхука — Channels::SECRET. */
        public string $channelAccount,
        /** Ідентичність клієнтки $client у боті (by_staff) з розмовою й повідомленнями. */
        public string $channelIdentity,
        /** Розмова $channelIdentity: повідомлення клієнтки й відповідь власниці (2.1.3); майстриня її не бачить. */
        public string $conversation,
    ) {}

    public static function create(TestCase $test, string $label): self
    {
        $today = CarbonImmutable::now(self::TZ)->startOfDay();
        $monday = $today->next(CarbonImmutable::MONDAY);
        $slug = 'iso-'.Str::lower($label).'-'.Str::lower(Str::random(8));
        $name = "Студія {$label} ".Str::random(6);

        // Тенант починає зі старого slug: PATCH /tenant нижче переносить його в tenant_slug_history.
        $owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => $slug.'-was', 'name' => $name]);
        $tenant = $owner['tenant'];
        $master = MasterApi::member('master', tenantId: $tenant, name: 'Марія');
        $ownerToken = MasterApi::token($owner['user'], $tenant);
        $masterToken = MasterApi::token($master['user'], $tenant);
        $logoutToken = MasterApi::token($owner['user'], $tenant, deviceId: 'device-logout');

        Seed::bookingRules($tenant);
        foreach ([$owner['staff'], $master['staff']] as $staff) {
            Seed::weeklyTemplate($tenant, $staff, $today->subDays(60)->toDateString(), null, array_map(
                fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
                [1, 2, 3, 4, 5],
            ));
        }

        $manicure = Seed::service($tenant, 60, ['name' => 'Манікюр', 'price_amount' => 50000]);
        $pedicure = Seed::service($tenant, 60, ['name' => 'Педикюр', 'price_amount' => 60000]);
        $design = Seed::addon($tenant, [$manicure], 30, ['price_amount' => 10000]);
        $combo = Seed::combo($tenant, [$manicure, $pedicure]);
        Seed::staffService($tenant, $master['staff'], $manicure, 75, 55000);

        $client = Seed::client($tenant, self::phone());
        $mergedClient = Seed::client($tenant, self::phone());
        Seed::db()->table('client_aliases')->insert(['tenant_id' => $tenant, 'client_id' => $client, 'alias_normalized' => 'іра', 'source' => 'manual']);
        PublicApi::consent();

        $api = fn (string $method, string $uri, array $body = [], array $headers = []): TestResponse => self::call($test, $ownerToken, $method, $uri, $body, $headers);
        $api('PATCH', '/api/v1/tenant', ['slug' => $slug], ['If-Match' => '1'])->assertOk();
        $api('PUT', "/api/v1/services/{$manicure}/aliases", ['aliases' => ['манік']])->assertOk();

        // Лендінг (1.3.1): чернетка без індексації (у /sitemap.xml фікстур немає), обкладинка, публікація, портфоліо.
        self::fakeMediaDisks();
        $api('PUT', '/api/v1/tenant/landing', self::landing($manicure))->assertOk();
        self::upload($test, $ownerToken, '/api/v1/tenant/landing/photos/hero', TestPhotos::jpeg(640, 400))->assertCreated();
        $api('POST', '/api/v1/tenant/landing/publish')->assertOk();
        $portfolioItem = self::upload($test, $ownerToken, '/api/v1/portfolio', TestPhotos::jpeg(400, 400), ['caption' => 'Френч'])
            ->assertCreated()->json('data.id');
        $exception = $api('POST', "/api/v1/staff/{$owner['staff']}/schedule/exceptions", [
            'date_from' => $monday->addDays(2)->toDateString(),
            'mode' => 'replace',
            'intervals' => [['start' => '10:00', 'end' => '16:00']],
        ])->assertCreated()->json('data.id');
        $period = $api('POST', '/api/v1/booking-rules/periods', [
            'date_from' => $monday->addDays(28)->toDateString(),
            'date_to' => $monday->addDays(34)->toDateString(),
            'confirmation_mode' => 'manual',
        ])->assertCreated()->json('data.id');
        $apiClient = $api('POST', '/api/v1/clients', ['display_name' => 'Оксана', 'phone' => self::localPhone()])->assertCreated()->json('data.id');
        $merge = $api('POST', '/api/v1/clients/merge', ['from_client_id' => $mergedClient, 'into_client_id' => $client])->assertCreated()->json('data.id');

        // Канали (2.1.1): бот тенанта, клієнтка пише йому (вебхук → inbound_events → ідентичність, розмова, повідомлення
        // на фейковому драйвері telegram), власниця прив'язує ідентичність до клієнтки; токен deep link на неї.
        Channels::useFakeDriver();
        $channelAccount = Channels::account($tenant);
        $telegramUser = random_int(100_000_000, 999_999_999);
        foreach (['start', 'text'] as $n => $fixture) {
            Channels::deliver($test, $channelAccount, Channels::from($telegramUser, $fixture, $n + 1))->assertOk();
        }
        $channelIdentity = (string) Seed::db()->table('channel_identities')->where('tenant_id', $tenant)->where('external_user_id', (string) $telegramUser)->value('id');
        $api('POST', "/api/v1/channel-identities/{$channelIdentity}/link", ['client_id' => $client])->assertOk();
        Seed::db()->table('channel_link_tokens')->insert([
            'tenant_id' => $tenant, 'token_hash' => hash('sha256', Str::random(32)), 'purpose' => 'client_link', 'client_id' => $client,
            'channel_identity_id' => $channelIdentity, 'expires_at' => now()->addDay(),
        ]);
        // Скринька (2.1.3): розмова з повідомленнями клієнтки (і сповіщенням inbox.attention), відповідь власниці.
        $conversation = (string) Seed::db()->table('conversations')->where('tenant_id', $tenant)->where('channel_identity_id', $channelIdentity)->value('id');
        $api('POST', "/api/v1/conversations/{$conversation}/messages", ['text' => 'Добрий день!'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        $book = fn (string $token, array $body): string => self::call(
            $test, $token, 'POST', '/api/v1/appointments', $body, ['Idempotency-Key' => (string) Str::uuid()],
        )->assertCreated()->json('data.id');
        $at = fn (CarbonImmutable $day, string $time): string => CarbonImmutable::parse($day->toDateString().' '.$time, self::TZ)->toIso8601String();

        $ownerAppointment = $book($ownerToken, ['client_id' => $client, 'service_id' => $manicure, 'addon_ids' => [$design], 'start' => $at($monday->addDay(), '10:00')]);
        $masterAppointment = $book($masterToken, ['client' => ['name' => 'Тетяна', 'phone' => self::localPhone()], 'service_id' => $manicure, 'start' => $at($monday->addDay(), '10:00')]);
        $completedAppointment = $book($ownerToken, ['client_id' => $apiClient, 'service_id' => $pedicure, 'start' => $at($today->subDays(7), '10:00'), 'outside_hours' => true]);
        $api('POST', "/api/v1/appointments/{$completedAppointment}/complete", ['final_price_amount' => 65000])->assertOk();
        $cancelledAppointment = $book($ownerToken, ['client_id' => $client, 'service_id' => $combo, 'start' => $at($monday->addDays(3), '10:00')]);
        $api('POST', "/api/v1/appointments/{$cancelledAppointment}/cancel", ['reason' => 'client_cancelled'])->assertOk();

        self::credits($tenant);
        $agentTurn = self::agentTurn($test, $ownerToken);
        $agentPlan = self::agentPlan($test, $ownerToken, $owner, $agentTurn, $monday->addDays(56)->toDateString());

        PublicApi::fakeTurnstile();
        app('auth')->forgetGuards();
        $test->flushHeaders();
        $publicBooking = $test->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/public/v1/{$slug}/bookings", [
            'service_id' => $manicure,
            'staff_id' => $owner['staff'],
            'start' => $at($monday->addDays(2), '12:00'),
            'name' => 'Ірина',
            'phone' => self::localPhone(),
            'consent' => ['document_version' => PublicApi::CONSENT_VERSION],
            'src' => 'qr',
            'turnstile_token' => PublicApi::TOKEN,
        ])->assertCreated();
        $publicAppointment = $publicBooking->json('data.public_id') ?? throw new RuntimeException('Public booking returned no public_id.');
        $manageCode = Str::afterLast((string) $publicBooking->json('data.manage_url'), '/b/');
        // Заглушка Turnstile забороняє будь-які інші HTTP-запити; E2E далі ходить у справжній сервер.
        Http::swap(new HttpFactory);

        return new self(
            tenant: $tenant,
            slug: $slug,
            name: $name,
            owner: $owner,
            master: $master,
            ownerToken: $ownerToken,
            masterToken: $masterToken,
            logoutToken: $logoutToken,
            manicure: $manicure,
            pedicure: $pedicure,
            design: $design,
            combo: $combo,
            client: $client,
            mergedClient: $mergedClient,
            apiClient: $apiClient,
            merge: $merge,
            exception: $exception,
            period: $period,
            ownerAppointment: $ownerAppointment,
            masterAppointment: $masterAppointment,
            completedAppointment: $completedAppointment,
            cancelledAppointment: $cancelledAppointment,
            publicAppointment: self::publicAppointmentId($tenant, $publicAppointment),
            manageCode: $manageCode,
            portfolioItem: $portfolioItem,
            monday: $monday->toDateString(),
            agentTurn: $agentTurn,
            agentPlan: $agentPlan,
            channelAccount: $channelAccount,
            channelIdentity: $channelIdentity,
            conversation: $conversation,
        );
    }

    /**
     * Облік витрат (1.5.1): ліміт (credit_allowances, credit_balances, grant у credit_ledger), факт LLM (usage_events,
     * usage у журналі, credit_daily_usage) і запис стрічки сповіщень власниці — тими самими Actions, що й у роботі;
     * шлюз OpenRouter (1.5.2): ai_payloads цього факту й ai_settings; розпізнавання мовлення (1.5.3): voice_inputs.
     */
    private static function credits(string $tenant): void
    {
        self::fakeVoiceDisk();
        app(TenantDb::class)->run($tenant, function (Connection $db) use ($tenant): void {
            $now = CarbonImmutable::now();
            app(SetCreditAllowance::class)->handle($db, $tenant, AllowanceSettings::defaults(), 'isolation', null, $now);
            $usage = app(RecordUsage::class)->handle($db, new UsageRecord(
                tenantId: $tenant,
                kind: UsageKind::Llm,
                purpose: UsagePurpose::MasterAgent,
                provider: 'openrouter',
                externalId: 'gen-'.Str::random(20),
                costMicros: 1_200,
                model: 'anthropic/claude-haiku-5.5',
                promptTokens: 900,
                completionTokens: 120,
            ), $now);
            // Шлюз OpenRouter (1.5.2): сирі запит і відповідь кроку LLM і налаштування AI тенанта з перевизначенням моделей.
            app(StoreAiPayload::class)->handle($db, $tenant, $usage->usageEventId, ['models' => ['anthropic/claude-haiku-5.5']], ['id' => 'gen-x'], $now);
            $db->table('ai_settings')->insert([
                'tenant_id' => $tenant,
                'model_overrides' => json_encode(['master_agent' => ['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0']]),
            ]);
            // Розпізнавання мовлення (1.5.3): голосовий вхід з аудіо на диску voice і розпізнаним текстом та текст
            // вбудованого розпізнавання Android.
            $voice = app(StoreVoiceInput::class)->handle($db, new NewVoiceInput($tenant, (string) file_get_contents(dirname(__DIR__).'/Media/audio/tone-2500ms.m4a'), 'audio/mp4'), $now);
            app(RecordVoiceTranscript::class)->handle($db, $voice->id, new Transcript(
                text: 'Запиши Ірину на завтра', words: [['word' => 'Запиши', 'start' => 0.0, 'end' => 0.4, 'confidence' => 0.5]], language: 'uk',
                model: 'elevenlabs/scribe-v2', generationId: 'gen-voice', fallbackUsed: false, costMicros: 150, audioSeconds: '2.500',
                latencyMs: 900, usageEventId: $usage->usageEventId, failedAttempts: [],
            ), $now);
            app(RecordDeviceTranscript::class)->handle($db, $tenant, 'Що вільне на завтра?', null, $now);
            app(NotifyTenantOwners::class)->handle($db, $tenant, new StaffNotice(
                StaffNotificationType::UsageReport,
                'Кредити AI і SMS: залишилось 99%',
                'За грудень використано: AI — 1%, SMS — 0%.',
                ['remaining_percent' => 99],
            ));
        });
    }

    /**
     * Агент майстра (1.5.5): хід через POST /agent/turns на заглушці AI (AI_DRIVER=stub, черга sync) — сесія, хід, кроки
     * LLM з викликом інструмента, ref сесії. Заглушка лишається до кінця тесту: жоден запит матриці не ходить в OpenRouter.
     */
    private static function agentTurn(TestCase $test, string $token): string
    {
        OpenRouterFake::catalog();
        config(['ai.driver' => 'stub']);

        $turn = self::call($test, $token, 'POST', '/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(),
            'input' => 'text',
            'text' => 'Що вільне на завтра?',
        ])->assertStatus(202)->json('data.id');

        return is_string($turn) ? $turn : throw new RuntimeException('POST /agent/turns returned no turn id.');
    }

    /**
     * План дій агента (1.5.6): чернетка ходу фікстури з двома пунктами (вихідний і перерва на далеку дату) → пропозиція →
     * правка (вимкнути перерву, ai_feedback) → підтвердження (виняток розкладу й action_log з планом) → відкат (план
     * відкату, виняток видалено). Тож у action_plans, action_items, ai_feedback і action_log є рядки обох тенантів.
     *
     * @param  array{tenant: string, user: string, staff: string, membership: string}  $owner
     */
    private static function agentPlan(TestCase $test, string $token, array $owner, string $turn, string $date): string
    {
        $session = (string) Seed::db()->table('agent_turns')->where('id', $turn)->value('session_id');
        $kit = MasterScenario::kit($owner, session: $session, turn: $turn);
        $plan = $kit->db->run($owner['tenant'], function (Connection $db) use ($kit, $owner, $date): ?ActionPlan {
            $kit->plan->add($db, [
                new PlanItem(null, 0, '', PlanItemType::SetDayOff, ['staff_id' => $owner['staff'], 'date' => $date]),
                new PlanItem(null, 0, '', PlanItemType::BlockTime, ['staff_id' => $owner['staff'], 'date' => $date, 'work' => [['start' => '12:00', 'end' => '13:00']]]),
            ]);

            return $kit->plan->finalize($db, CarbonImmutable::now());
        }) ?? throw new RuntimeException('The fixture plan was not proposed.');

        self::call($test, $token, 'PATCH', "/api/v1/agent/plans/{$plan->id}/items/2", ['toggle' => ['key' => 'enabled', 'value' => false]], ['If-Match' => '1'])->assertOk();
        self::call($test, $token, 'POST', "/api/v1/agent/plans/{$plan->id}/confirm", ['version' => 2], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        self::call($test, $token, 'POST', "/api/v1/agent/plans/{$plan->id}/undo")->assertOk();

        return $plan->id;
    }

    /**
     * Тіло PUT /tenant/landing фікстури: власна послуга, без індексації.
     *
     * @return array<string, mixed>
     */
    public static function landing(string $serviceId): array
    {
        return [
            'accent_color' => 'teal',
            'headline' => 'Ізоляція',
            'about' => 'Опис',
            'contacts' => [['kind' => 'phone', 'visible' => true]],
            'services' => [['service_id' => $serviceId, 'visible' => true]],
            'blocks' => [],
            'indexable' => false,
        ];
    }

    /** Аудіо голосових входів фікстур — на тимчасовому диску (Storage::fake), один раз на тест. */
    private static function fakeVoiceDisk(): void
    {
        if (! str_contains(Storage::disk('voice')->path(''), 'framework/testing/disks')) {
            Storage::fake('voice');
        }
    }

    /**
     * Multipart-запит API майстра (фото лендінгу й портфоліо).
     *
     * @param  array<string, string>  $fields
     */
    private static function upload(TestCase $test, string $token, string $uri, string $photo, array $fields = []): TestResponse
    {
        app('auth')->forgetGuards();
        $test->flushHeaders();

        return $test->withToken($token)->withHeaders(['Accept' => 'application/json'])->post($uri, ['photo' => TestPhotos::upload($photo), ...$fields]);
    }

    /**
     * Фото фікстур — на тимчасових дисках (Storage::fake), один раз на тест: друга фікстура не стирає файлів першої.
     */
    private static function fakeMediaDisks(): void
    {
        foreach ([LandingMedia::PUBLIC_DISK, LandingMedia::ORIGINALS_DISK] as $disk) {
            if (! str_contains(Storage::disk($disk)->path(''), 'framework/testing/disks')) {
                Storage::fake($disk);
            }
        }
    }

    /**
     * Запит API майстра з Bearer-токеном у процесі тесту (як у тестах API: без стану автентифікації попереднього запиту).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function call(TestCase $test, string $token, string $method, string $uri, array $body = [], array $headers = []): TestResponse
    {
        app('auth')->forgetGuards();
        $test->flushHeaders();

        return $test->withToken($token)->withHeaders($headers)->json($method, $uri, $body);
    }

    /** Дата через $days днів від наступного понеділка. */
    public function day(int $days = 0): string
    {
        return CarbonImmutable::parse($this->monday)->addDays($days)->toDateString();
    }

    /** Момент ISO 8601 у поясі тенанта: день від наступного понеділка й час HH:MM. */
    public function at(int $days, string $time): string
    {
        return CarbonImmutable::parse($this->day($days).' '.$time, self::TZ)->toIso8601String();
    }

    /** Мобільний номер E.164, якого ще немає (випадковий). */
    public static function phone(): string
    {
        return '+38067'.random_int(1_000_000, 9_999_999);
    }

    /** Мобільний номер, як його вводять у форму: 067…. */
    public static function localPhone(): string
    {
        return '0'.substr(self::phone(), 4);
    }

    /**
     * Публічна відповідь віддає public_id запису (арх. 4.0), а тестам ізоляції потрібен id.
     */
    private static function publicAppointmentId(string $tenant, string $publicId): string
    {
        $id = Seed::db()->table('appointments')->where('tenant_id', $tenant)->where('public_id', $publicId)->value('id');

        return is_string($id) ? $id : throw new RuntimeException("No appointment with public id {$publicId}.");
    }
}
