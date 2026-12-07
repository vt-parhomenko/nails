<?php

use App\Modules\Ai\Enums\AgentActor;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Enums\AgentSurface;
use App\Modules\Ai\Enums\AgentTurnInput;
use App\Modules\Ai\Enums\AgentTurnStatus;
use App\Modules\Ai\Enums\AiFeedbackKind;
use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Enums\OpenRouterKey;
use App\Modules\Ai\Enums\PlanConfirmedVia;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Enums\VoiceInputStatus;
use App\Modules\Ai\Enums\VoiceSttMode;
use App\Modules\Billing\Enums\AiModelKind;
use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Enums\ProviderPriceUnit;
use App\Modules\Billing\Enums\SystemCostKind;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Enums\UsageStatus;
use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Booking\Enums\ReferralSource;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Catalog\Enums\AliasSource;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Models\CatalogService;
use App\Modules\Catalog\Models\Service;
use App\Modules\Clients\Enums\ClientAliasSource;
use App\Modules\Clients\Enums\ConsentDocumentKind;
use App\Modules\Clients\Enums\ConsentSource;
use App\Modules\Clients\Enums\IdentityChannel;
use App\Modules\Clients\Enums\IdentityLinkStatus;
use App\Modules\Clients\Enums\IdentityPhoneSource;
use App\Modules\Clients\Enums\MergeReason;
use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Identity\Enums\MembershipStatus;
use App\Modules\Messaging\Enums\ChannelAccountStatus;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\ConversationAiState;
use App\Modules\Messaging\Enums\InboundSource;
use App\Modules\Messaging\Enums\LinkTokenPurpose;
use App\Modules\Messaging\Enums\MessageAuthor;
use App\Modules\Messaging\Enums\MessageDeliveryStatus;
use App\Modules\Messaging\Enums\MessageDirection;
use App\Modules\Messaging\Enums\MessageGuardStatus;
use App\Modules\Notifications\Enums\StaffNotificationType;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\ExceptionSource;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Modules\Tenants\Enums\AddressPrecision;
use App\Modules\Tenants\Enums\ImageStatus;
use App\Modules\Tenants\Enums\TenantMode;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantSlug;
use App\Platform\Audit\ActorKind;
use App\Platform\Http\Idempotency\IdempotencyStatus;
use App\Platform\Support\Casts\PostgresTextArray;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Schema\Seed;

/*
 * Мінімальна схема наскрізного зрізу (задача 1.1.3, арх. 4): обмеження БД, які тримають правила домену
 * незалежно від коду. Ізоляцію тенантів перевіряють тести tests/Feature/Tenancy (каталог RLS і привілеї).
 */

function asTenant(string $tenantId, Closure $fn): mixed
{
    return app(TenantDb::class)->run($tenantId, $fn);
}

it('installs the extensions used by the schema', function () {
    $extensions = Seed::db()->table('pg_extension')->pluck('extname')->all();

    expect($extensions)->toContain('btree_gist', 'pg_trgm');
});

describe('tenants', function () {
    it('creates a tenant hidden from the catalog and with empty public contacts', function () {
        $tenant = Seed::tenant(['slug' => 'olena-nails', 'name' => 'Олена Манікюр']);

        $row = Seed::db()->table('tenants')->where('id', $tenant)->first();
        $model = asTenant($tenant, fn () => Tenant::query()->findOrFail($tenant));

        expect($row->show_in_catalog)->toBeFalse()
            ->and($row->contacts)->toBe('{}')
            ->and($row->settings)->toBe('{}')
            ->and($row->address_precision)->toBe('exact')
            ->and([$row->city, $row->address, $row->lat, $row->lng])->toBe([null, null, null, null])
            ->and([$row->mode, $row->status, $row->timezone, $row->currency, $row->locale])->toBe(['solo', 'active', 'Europe/Kyiv', 'UAH', 'uk'])
            ->and($model->show_in_catalog)->toBeFalse()
            ->and($model->contacts)->toBe([])
            ->and($model->mode)->toBe(TenantMode::Solo)
            ->and($model->address_precision)->toBe(AddressPrecision::Exact);
    });

    it('keeps show_in_catalog out of the profile API: not serialized and not mass assignable', function () {
        $tenant = Seed::tenant();

        asTenant($tenant, function () use ($tenant) {
            $model = Tenant::query()->findOrFail($tenant);
            $model->fill(['show_in_catalog' => true, 'city' => 'Київ', 'contacts' => ['instagram_username' => 'olena.nails']]);
            $model->save();

            expect($model->toArray())->not->toHaveKey('show_in_catalog')
                ->and($model->toArray())->toHaveKey('city', 'Київ');
        });

        $row = Seed::db()->table('tenants')->where('id', $tenant)->first();

        expect($row->show_in_catalog)->toBeFalse()
            ->and(json_decode($row->contacts, true))->toBe(['instagram_username' => 'olena.nails']);
    });

    it('stores emptied contacts as a JSON object, not an array', function () {
        $tenant = Seed::tenant(['contacts' => '{"phone_public":"+380671234567"}']);

        asTenant($tenant, function () use ($tenant) {
            $model = Tenant::query()->findOrFail($tenant);
            $model->contacts = [];
            $model->save();
        });

        expect(Seed::db()->table('tenants')->where('id', $tenant)->value('contacts'))->toBe('{}')
            ->and(Seed::sqlState(fn () => Seed::tenant(['contacts' => '[]'])))->toBe('23514');
    });

    it('accepts only well-formed, non-reserved slugs', function (string $slug, bool $valid) {
        expect(Seed::sqlState(fn () => Seed::tenant(['slug' => $slug])))->toBe($valid ? null : '23514')
            ->and(TenantSlug::isValid($slug))->toBe($valid);
    })->with([
        'simple' => ['olena', true],
        'digits and hyphen' => ['studio-24', true],
        'max length' => [str_repeat('a', 40), true],
        'too short' => ['ab', false],
        'too long' => [str_repeat('a', 41), false],
        'uppercase' => ['Olena', false],
        'leading hyphen' => ['-olena', false],
        'trailing hyphen' => ['olena-', false],
        'cyrillic' => ['олена', false],
        'dot' => ['olena.nails', false],
        'reserved' => ['admin', false],
    ]);

    it('rejects every reserved slug from TenantSlug', function () {
        $accepted = array_filter(TenantSlug::RESERVED, fn (string $slug) => Seed::sqlState(fn () => Seed::tenant(['slug' => $slug])) === null);

        expect($accepted)->toBe([]);
    });

    it('requires both coordinates or none, within range', function () {
        expect(Seed::sqlState(fn () => Seed::tenant(['lat' => '50.450100', 'lng' => '30.523400'])))->toBeNull()
            ->and(Seed::sqlState(fn () => Seed::tenant(['lat' => '50.450100'])))->toBe('23514')
            ->and(Seed::sqlState(fn () => Seed::tenant(['lat' => '91', 'lng' => '30'])))->toBe('23514');
    });
});

describe('services and the global catalog', function () {
    it('lets nails_app create a tenant service that references the catalog it can only read', function () {
        $tenant = Seed::tenant();
        $catalog = Seed::catalog();

        $service = asTenant($tenant, fn () => Service::query()->create([
            'catalog_service_id' => $catalog['service'],
            'catalog_category_id' => $catalog['category'],
            'name' => 'Манікюр з покриттям',
            'duration_min' => 90,
            'price_amount' => 60000,
        ]));

        expect($service->tenant_id)->toBe($tenant)
            ->and(Seed::db()->table('services')->where('id', $service->id)->value('kind'))->toBe('main');
    });

    it('forbids deleting a catalog position used by a service', function () {
        $tenant = Seed::tenant();
        $catalog = Seed::catalog();
        Seed::db()->table('services')->insert([
            'tenant_id' => $tenant, 'catalog_service_id' => $catalog['service'], 'catalog_category_id' => $catalog['category'],
            'name' => 'Манікюр', 'duration_min' => 60,
        ]);

        expect(Seed::sqlState(fn () => Seed::db()->table('catalog_services')->where('id', $catalog['service'])->delete()))->toBe('23001');
    });

    it('validates duration by kind and requires a category for catalog services', function (array $attributes, ?string $state) {
        $tenant = Seed::tenant();
        $catalog = Seed::catalog();
        $row = array_merge(['tenant_id' => $tenant, 'name' => 'Послуга', 'duration_min' => 60], $attributes);

        if (($row['catalog_service_id'] ?? null) === 'catalog') {
            $row['catalog_service_id'] = $catalog['service'];
        }

        expect(Seed::sqlState(fn () => Seed::db()->table('services')->insert($row)))->toBe($state);
    })->with([
        'custom main' => [[], null],
        'main without duration' => [['duration_min' => 0], '23514'],
        'addon without duration' => [['kind' => 'addon', 'duration_min' => 0], null],
        'negative price' => [['price_amount' => -1], '23514'],
        'catalog service without category' => [['catalog_service_id' => 'catalog'], '23514'],
    ]);

    it('keeps catalog codes immutable', function () {
        $catalog = Seed::catalog();

        expect(Seed::sqlState(fn () => Seed::db()->table('catalog_services')->where('id', $catalog['service'])->update(['code' => 'renamed'])))->toBe('23514')
            ->and(Seed::sqlState(fn () => Seed::db()->table('catalog_categories')->where('id', $catalog['category'])->update(['code' => 'renamed'])))->toBe('23514')
            ->and(Seed::sqlState(fn () => Seed::db()->table('catalog_services')->where('id', $catalog['service'])->update(['name_uk' => 'Нова назва', 'is_active' => false])))->toBeNull();
    });

    it('reads catalog synonyms as a list of strings', function () {
        $catalog = Seed::catalog();
        $synonyms = ['нігті', 'гель-лак', 'з комою, і "лапками"', 'зі \\ слешем'];
        Seed::db()->table('catalog_services')->where('id', $catalog['service'])->update(['synonyms' => PostgresTextArray::format($synonyms)]);

        $service = CatalogService::query()->findOrFail($catalog['service']);

        expect($service->synonyms)->toBe($synonyms)
            ->and($service->default_kind)->toBe(ServiceKind::Main)
            ->and(Seed::sqlState(fn () => Seed::db()->statement('update catalog_services set synonyms = array[null]::text[]')))->toBe('23514');
    });
});

describe('schedule and booking rules', function () {
    it('forbids overlapping weekly template versions of one staff', function () {
        $tenant = Seed::tenant();
        $staff = Seed::staff($tenant);
        $insert = fn (string $from, ?string $to, ?string $staffId = null) => Seed::sqlState(fn () => Seed::db()->table('schedule_templates')->insert([
            'tenant_id' => $tenant, 'staff_id' => $staffId ?? $staff, 'valid_from' => $from, 'valid_to' => $to,
        ]));

        expect($insert('2026-12-01', '2026-12-31'))->toBeNull()
            ->and($insert('2026-12-31', null))->toBe('23P01')
            ->and($insert('2027-01-01', null))->toBeNull()
            ->and($insert('2026-12-15', null, Seed::staff($tenant)))->toBeNull();
    });

    it('requires intervals inside one day', function () {
        $tenant = Seed::tenant();
        $template = (string) Str::uuid7();
        Seed::db()->table('schedule_templates')->insert(['id' => $template, 'tenant_id' => $tenant, 'staff_id' => Seed::staff($tenant), 'valid_from' => '2026-12-01']);
        $interval = fn (int $weekday, string $start, string $end) => Seed::sqlState(fn () => Seed::db()->table('schedule_template_intervals')->insert([
            'tenant_id' => $tenant, 'template_id' => $template, 'weekday' => $weekday, 'start_time' => $start, 'end_time' => $end,
        ]));

        expect($interval(1, '10:00', '18:00'))->toBeNull()
            ->and($interval(1, '22:00', '02:00'))->toBe('23514')
            ->and($interval(8, '10:00', '18:00'))->toBe('23514');
    });

    it('keeps one complete default row of booking rules and non-overlapping periods', function () {
        $tenant = Seed::tenant();
        $defaults = [
            'tenant_id' => $tenant, 'min_lead_minutes' => 120, 'horizon_days' => 60, 'default_buffer_before_min' => 0,
            'default_buffer_after_min' => 0, 'compaction_enabled' => true, 'compaction_slots' => 3, 'confirmation_mode' => 'auto',
            'reminders_enabled' => true, 'reminder_time' => '18:00', 'allow_any_staff' => false,
        ];
        $insert = fn (array $row) => Seed::sqlState(fn () => Seed::db()->table('booking_rules')->insert($row));

        expect($insert($defaults))->toBeNull()
            ->and($insert($defaults))->toBe('23505')
            ->and($insert(['tenant_id' => Seed::tenant(), 'min_lead_minutes' => 60]))->toBe('23514')
            ->and($insert(['tenant_id' => $tenant, 'date_from' => '2026-12-20', 'date_to' => '2026-12-31', 'min_lead_minutes' => 0]))->toBeNull()
            ->and($insert(['tenant_id' => $tenant, 'date_from' => '2026-12-31', 'date_to' => '2027-01-05']))->toBe('23P01')
            ->and($insert(['tenant_id' => $tenant, 'date_from' => '2027-01-01', 'date_to' => '2027-01-05']))->toBeNull()
            ->and($insert(['tenant_id' => $tenant, 'date_to' => '2027-02-01']))->toBe('23514');
    });
});

describe('clients and memberships', function () {
    it('keeps the phone unique among live clients of a tenant only', function () {
        $tenant = Seed::tenant();
        $first = Seed::client($tenant, '+380671234567');

        expect(Seed::sqlState(fn () => Seed::client($tenant, '+380671234567')))->toBe('23505')
            ->and(Seed::sqlState(fn () => Seed::client(Seed::tenant(), '+380671234567')))->toBeNull()
            ->and(Seed::sqlState(fn () => Seed::client($tenant, '0671234567')))->toBe('23514');

        Seed::db()->table('clients')->where('id', $first)->update(['erased_at' => now()]);

        expect(Seed::sqlState(fn () => Seed::client($tenant, '+380671234567')))->toBeNull();
    });

    it('finds clients by a fuzzy name under nails_app', function () {
        $tenant = Seed::tenant();
        Seed::db()->table('clients')->insert([
            ['tenant_id' => $tenant, 'display_name' => 'Олена Петренко'],
            ['tenant_id' => $tenant, 'display_name' => 'Ірина'],
        ]);

        $found = asTenant($tenant, fn (Connection $db) => $db->table('clients')
            ->whereRaw('lower(display_name) % ?', ['олена петренко'])
            ->pluck('display_name')->all());

        expect($found)->toBe(['Олена Петренко']);
    });

    it('binds a membership only to staff of the same tenant', function () {
        $a = Seed::tenant();
        $b = Seed::tenant();
        $user = Seed::user();

        expect(Seed::sqlState(fn () => Seed::membership($a, $user, Seed::staff($b))))->toBe('23503')
            ->and(Seed::sqlState(fn () => Seed::membership($a, $user, Seed::staff($a))))->toBeNull()
            ->and(Seed::sqlState(fn () => Seed::membership($a, $user, Seed::staff($a))))->toBe('23505');
    });
});

describe('appointments', function () {
    it('computes occupied from times and buffers and recomputes it on any change', function () {
        $tenant = Seed::tenant();
        $row = Seed::appointment($tenant, Seed::staff($tenant), Seed::client($tenant), '2026-12-10 10:00+00', '2026-12-10 11:00+00', [
            'buffer_before_min' => 10, 'buffer_after_min' => 15, 'occupied' => '[2000-01-01,2000-01-02)',
        ]);
        $occupied = fn () => Seed::db()->table('appointments')->where('id', $row['id'])->value('occupied');

        asTenant($tenant, fn (Connection $db) => $db->table('appointments')->insert($row));
        $inserted = $occupied();

        asTenant($tenant, fn (Connection $db) => $db->table('appointments')->where('id', $row['id'])->update(['buffer_after_min' => 0]));
        $rebuffered = $occupied();

        asTenant($tenant, fn (Connection $db) => $db->table('appointments')->where('id', $row['id'])->update(['occupied' => '[2000-01-01,2000-01-02)']));

        expect($inserted)->toBe('["2026-12-10 09:50:00+00","2026-12-10 11:15:00+00")')
            ->and($rebuffered)->toBe('["2026-12-10 09:50:00+00","2026-12-10 11:00:00+00")')
            ->and($occupied())->toBe($rebuffered);
    });

    it('casts an appointment through the Eloquent model with a random public id', function () {
        $tenant = Seed::tenant();
        $row = Seed::appointment($tenant, Seed::staff($tenant), Seed::client($tenant), '2026-12-10 10:00+00', '2026-12-10 11:00+00', ['referral_src' => 'qr']);
        Seed::db()->table('appointments')->insert($row);

        $appointment = asTenant($tenant, fn () => Appointment::query()->findOrFail($row['id']));

        expect($appointment->status)->toBe(AppointmentStatus::Confirmed)
            ->and($appointment->source)->toBe(AppointmentSource::Web)
            ->and($appointment->referral_src)->toBe(ReferralSource::Qr)
            ->and($appointment->created_by_type)->toBe(ActorKind::ClientWeb)
            ->and($appointment->starts_at->toIso8601String())->toBe('2026-12-10T10:00:00+00:00')
            ->and(Str::isUuid($appointment->public_id))->toBeTrue()
            ->and($appointment->public_id)->not->toBe($appointment->id);
    });

    it('rejects an appointment that ends before it starts', function () {
        $tenant = Seed::tenant();
        $row = Seed::appointment($tenant, Seed::staff($tenant), Seed::client($tenant), '2026-12-10 11:00+00', '2026-12-10 10:00+00');

        expect(Seed::sqlState(fn () => Seed::db()->table('appointments')->insert($row)))->toBe('23514');
    });
});

it('returns the stored idempotency key on a conflicting insert (PG 19 ON CONFLICT DO SELECT)', function () {
    $tenant = Seed::tenant();
    $key = (string) Str::uuid();
    $sql = <<<'SQL'
        insert into idempotency_keys (tenant_id, scope, key, request_id, request_sha256)
        values (?, 'bookings', ?, ?, ?)
        on conflict (tenant_id, scope, key) do select for update
        returning request_id
        SQL;

    $first = (string) Str::uuid();
    $second = (string) Str::uuid();
    $returned = fn (string $requestId) => asTenant($tenant, fn (Connection $db) => $db->selectOne($sql, [$tenant, $key, $requestId, hash('sha256', 'body')])->request_id);

    expect($returned($first))->toBe($first)
        ->and($returned($second))->toBe($first)
        ->and(DB::connection('pgsql_migrator')->table('idempotency_keys')->count())->toBe(1);
});

it('matches every PHP enum to the CHECK constraint of its column', function (string $enum, string $table, string $constraint) {
    $cases = array_map(fn (BackedEnum $case) => (string) $case->value, $enum::cases());
    sort($cases);

    expect(Seed::checkValues($table, $constraint))->toBe($cases);
})->with([
    [TenantMode::class, 'tenants', 'tenants_mode_check'],
    [TenantStatus::class, 'tenants', 'tenants_status_check'],
    [AddressPrecision::class, 'tenants', 'tenants_address_precision_check'],
    [ImageStatus::class, 'portfolio_items', 'portfolio_items_status_check'],
    [MembershipRole::class, 'tenant_memberships', 'tenant_memberships_role_check'],
    [MembershipStatus::class, 'tenant_memberships', 'tenant_memberships_status_check'],
    [ServiceKind::class, 'services', 'services_kind_check'],
    [ServiceKind::class, 'appointment_items', 'appointment_items_kind_check'],
    [AliasSource::class, 'service_aliases', 'service_aliases_source_check'],
    [IntervalKind::class, 'schedule_template_intervals', 'schedule_template_intervals_kind_check'],
    [IntervalKind::class, 'schedule_exception_intervals', 'schedule_exception_intervals_kind_check'],
    [ExceptionMode::class, 'schedule_exceptions', 'schedule_exceptions_mode_check'],
    [ExceptionSource::class, 'schedule_exceptions', 'schedule_exceptions_source_check'],
    [ActorKind::class, 'schedule_exceptions', 'schedule_exceptions_created_by_type_check'],
    [ConfirmationMode::class, 'booking_rules', 'booking_rules_confirmation_mode_check'],
    [ConsentSource::class, 'client_consents', 'client_consents_source_check'],
    [ClientAliasSource::class, 'client_aliases', 'client_aliases_source_check'],
    [MergeReason::class, 'client_merges', 'client_merges_reason_check'],
    [ActorKind::class, 'client_merges', 'client_merges_performed_by_type_check'],
    [IdentityChannel::class, 'channel_identities', 'channel_identities_channel_check'],
    [IdentityLinkStatus::class, 'channel_identities', 'channel_identities_link_status_check'],
    [IdentityPhoneSource::class, 'channel_identities', 'channel_identities_phone_source_check'],
    [ChannelKind::class, 'channel_accounts', 'channel_accounts_channel_check'],
    [ChannelAccountStatus::class, 'channel_accounts', 'channel_accounts_status_check'],
    [InboundSource::class, 'inbound_events', 'inbound_events_source_check'],
    [LinkTokenPurpose::class, 'channel_link_tokens', 'channel_link_tokens_purpose_check'],
    [ChannelKind::class, 'conversations', 'conversations_channel_check'],
    [ConversationAiState::class, 'conversations', 'conversations_ai_state_check'],
    [MessageDirection::class, 'messages', 'messages_direction_check'],
    [MessageAuthor::class, 'messages', 'messages_author_type_check'],
    [MessageDeliveryStatus::class, 'messages', 'messages_delivery_status_check'],
    [MessageGuardStatus::class, 'messages', 'messages_guard_status_check'],
    [ConsentDocumentKind::class, 'consent_documents', 'consent_documents_kind_check'],
    [AppointmentStatus::class, 'appointments', 'appointments_status_check'],
    [AppointmentSource::class, 'appointments', 'appointments_source_check'],
    [ReferralSource::class, 'appointments', 'appointments_referral_src_check'],
    [ActorKind::class, 'appointments', 'appointments_created_by_type_check'],
    [ActorKind::class, 'appointments', 'appointments_cancelled_by_check'],
    [CancelReason::class, 'appointments', 'appointments_cancel_reason_check'],
    [ActorKind::class, 'appointment_events', 'appointment_events_actor_type_check'],
    [ActorKind::class, 'action_log', 'action_log_actor_type_check'],
    [IdempotencyStatus::class, 'idempotency_keys', 'idempotency_keys_status_check'],
    [AiModelKind::class, 'ai_models', 'ai_models_kind_check'],
    [ProviderPriceUnit::class, 'provider_prices', 'provider_prices_unit_check'],
    [SystemCostKind::class, 'system_costs', 'system_costs_kind_check'],
    [UsageKind::class, 'usage_events', 'usage_events_kind_check'],
    [UsagePurpose::class, 'usage_events', 'usage_events_purpose_check'],
    [CostStatus::class, 'usage_events', 'usage_events_cost_status_check'],
    [UsageStatus::class, 'usage_events', 'usage_events_status_check'],
    [LedgerEntryType::class, 'credit_ledger', 'credit_ledger_entry_type_check'],
    [UsageKind::class, 'credit_ledger', 'credit_ledger_usage_kind_check'],
    [StaffNotificationType::class, 'staff_notifications', 'staff_notifications_type_check'],
    [OpenRouterKey::class, 'ai_key_usage_snapshots', 'ai_key_usage_snapshots_key_check'],
    [VoiceSttMode::class, 'voice_inputs', 'voice_inputs_stt_mode_check'],
    [VoiceInputStatus::class, 'voice_inputs', 'voice_inputs_status_check'],
    [AgentSurface::class, 'agent_sessions', 'agent_sessions_surface_check'],
    [AgentActor::class, 'agent_turns', 'agent_turns_actor_check'],
    [AgentTurnInput::class, 'agent_turns', 'agent_turns_input_type_check'],
    [AgentTurnStatus::class, 'agent_turns', 'agent_turns_status_check'],
    [AgentRefType::class, 'agent_refs', 'agent_refs_entity_type_check'],
    [PlanOrigin::class, 'action_plans', 'action_plans_origin_check'],
    [PlanStatus::class, 'action_plans', 'action_plans_status_check'],
    [PlanConfirmedVia::class, 'action_plans', 'action_plans_confirmed_via_check'],
    [PlanItemType::class, 'action_items', 'action_items_type_check'],
    [ItemValidation::class, 'action_items', 'action_items_validation_status_check'],
    [ItemExecStatus::class, 'action_items', 'action_items_exec_status_check'],
    [AiFeedbackKind::class, 'ai_feedback', 'ai_feedback_kind_check'],
]);
