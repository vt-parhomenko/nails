<?php

namespace App\Modules\Ops\Support;

use App\Modules\Booking\Actions\CompleteAppointment;
use App\Modules\Booking\Actions\CreateStaffAppointment;
use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\StaffBooking;
use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Actions\SetServiceAliases;
use App\Modules\Catalog\Data\NewService;
use App\Modules\Clients\Actions\CreateClient;
use App\Modules\Clients\Actions\RememberClientAlias;
use App\Modules\Clients\Data\NewClient;
use App\Modules\Clients\Enums\ClientAliasSource;
use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Ops\Contracts\EvalFixtures;
use App\Modules\Ops\Data\EvalFixture;
use App\Modules\Ops\Data\EvalFixturePatch;
use App\Modules\Scheduling\Actions\CreateScheduleException;
use App\Modules\Scheduling\Actions\SetWeeklyTemplate;
use App\Modules\Scheduling\Data\NewScheduleException;
use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Modules\Tenants\Actions\AddStaffMember;
use App\Modules\Tenants\Actions\CreateTenant;
use App\Modules\Tenants\Data\CreatedTenant;
use App\Modules\Tenants\Data\NewTenant;
use App\Modules\Tenants\Enums\TenantMode;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\OpsDb;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Фікстури evals агента майстра (арх. 8.10; задача 1.5.7) — evals/fixtures/{solo_basic,studio}.json.
 *
 * Кабінет будують ті самі Actions, що й застосунок (як demo:seed): тенант і послуги — однією транзакцією під nails_ops
 * (арх. 5.5), решта — у транзакціях тенанта під nails_app. Щоб були записи в минулому (виконані візити, від яких
 * рахуються «вже була», остання послуга й давність), годинник застосунку переводиться назад: старт кабінету — за день
 * до найранішого запису, далі кожен запис створюється за годину до свого початку, виконаний — позначається за годину
 * після кінця. Наприкінці годинник повертається туди, де був (кейс ставить своє «зараз»).
 *
 * Коментар клієнтки до запису пишеться напряму: поля форми, що його заповнює, на етапі 1 ще немає (арх. 8.8.1), а
 * кейси інджекшену (1.5.8) кладуть атаку саме туди. Ім'я з поправки — те, яке клієнтка «ввела у формі».
 *
 * Працює лише в середовищах eval і testing.
 */
final readonly class EvalFixtureBuilder implements EvalFixtures
{
    public const array FIXTURES = ['solo_basic', 'studio'];

    public function __construct(
        private OpsDb $opsDb,
        private TenantDb $tenantDb,
        private CreateTenant $createTenant,
        private CreateService $createService,
        private SetServiceAliases $serviceAliases,
        private SetWeeklyTemplate $weeklyTemplate,
        private CreateScheduleException $scheduleException,
        private AddStaffMember $addStaff,
        private CreateClient $createClient,
        private RememberClientAlias $clientAlias,
        private CreateStaffAppointment $createAppointment,
        private CompleteAppointment $completeAppointment,
    ) {}

    public function create(string $fixture, array $patches = []): EvalFixture
    {
        if (! app()->environment('eval', 'testing')) {
            throw new LogicException('Eval fixtures are created only in the eval and testing environments.');
        }

        $data = self::load($fixture);
        $previous = CarbonImmutable::getTestNow();
        $now = CarbonImmutable::now();

        try {
            return $this->build($fixture, $data, self::patched($data, $patches), $now);
        } finally {
            CarbonImmutable::setTestNow($previous);
        }
    }

    public function defaultNow(string $fixture): string
    {
        return (string) self::load($fixture)['now'];
    }

    public function keys(): array
    {
        $keys = [];

        foreach (self::FIXTURES as $fixture) {
            $data = self::load($fixture);
            $keys[$fixture] = ['owner', (string) $data['owner']['key'], ...array_column($data['masters'], 'key'), ...array_column($data['services'], 'key'), ...array_column($data['clients'], 'key'), ...array_column($data['appointments'], 'key')];
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{names: array<string, string>, comments: array<string, string>}  $patches
     */
    private function build(string $fixture, array $data, array $patches, CarbonImmutable $now): EvalFixture
    {
        $tz = (string) $data['timezone'];
        $appointments = $data['appointments'];
        usort($appointments, static fn (array $a, array $b): int => strcmp((string) $a['start'], (string) $b['start']));
        $earliest = $appointments === [] ? $now : CarbonImmutable::parse((string) $appointments[0]['start'], $tz);
        $start = ($earliest->lessThan($now) ? $earliest : $now)->setTimezone($tz)->subDay()->setTime(8, 0);
        CarbonImmutable::setTestNow($start);

        $mode = $data['mode'] === 'studio' ? TenantMode::Studio : TenantMode::Solo;
        $suffix = strtolower(Str::random(12));

        /** @var array{CreatedTenant, array<string, string>} $created */
        $created = $this->opsDb->run(function (Connection $db) use ($data, $mode, $suffix, $tz): array {
            $tenant = $this->createTenant->handle($db, new NewTenant(
                name: 'Evals '.$suffix,
                slug: 'eval-'.$suffix,
                mode: $mode,
                timezone: $tz,
                ownerPhoneE164: self::phone(),
                ownerName: (string) $data['owner']['name'],
            ));
            $services = [];

            foreach ($data['services'] as $position => $service) {
                $services[(string) $service['key']] = $this->createService->handle($db, $tenant->tenantId, new NewService(
                    name: (string) $service['name'],
                    durationMin: (int) $service['duration'],
                    priceAmount: (int) $service['price'],
                    position: $position + 1,
                ), ActorKind::Ops, null);
            }

            return [$tenant, $services];
        });
        [$tenant, $keys] = $created;
        $tenantId = $tenant->tenantId;
        $ownerKey = (string) $data['owner']['key'];
        $actors = ['owner' => ['user_id' => $tenant->ownerUserId, 'staff_id' => $tenant->staffId, 'membership_id' => $tenant->membershipId]];
        $keys[$ownerKey] = $tenant->staffId;

        $this->tenantDb->run($tenantId, function (Connection $db) use ($data, $tenantId, $tenant, $ownerKey, $patches, &$keys, &$actors): void {
            $this->weeklyTemplate->handle($db, $tenantId, $tenant->staffId, null, self::intervals($data['template']), ActorKind::Ops, null);

            foreach ($data['masters'] as $master) {
                $added = $this->addStaff->handle($db, $tenantId, self::phone(), (string) $master['name'], MembershipRole::Master);
                $keys[(string) $master['key']] = $added->staffId;
                $actors[(string) $master['key']] = ['user_id' => $added->userId, 'staff_id' => $added->staffId, 'membership_id' => $added->membershipId];
                $this->weeklyTemplate->handle($db, $tenantId, $added->staffId, null, self::intervals($master['template']), ActorKind::Ops, null);
            }

            foreach ($data['exceptions'] as $exception) {
                $intervals = array_values(array_map(static fn (array $w): ScheduleInterval => new ScheduleInterval(null, (string) $w[0], (string) $w[1]), $exception['work']));
                $this->scheduleException->handle($db, $tenantId, $keys[(string) ($exception['master'] ?? $ownerKey)], new NewScheduleException(
                    (string) $exception['date'], (string) $exception['date'], ExceptionMode::Replace, $intervals,
                ), ActorKind::Ops, null);
            }

            foreach ($data['services'] as $service) {
                if (($service['aliases'] ?? []) !== []) {
                    $this->serviceAliases->handle($db, $tenantId, $keys[(string) $service['key']], array_values($service['aliases']), ActorKind::Ops, null);
                }
            }

            foreach ($data['clients'] as $client) {
                $key = (string) $client['key'];
                $keys[$key] = $this->createClient->handle($db, $tenantId, new NewClient(
                    $patches['names'][$key] ?? (string) $client['name'],
                    isset($client['phone']) ? (string) $client['phone'] : null,
                ), ActorKind::Ops, $tenant->staffId);

                foreach ($client['aliases'] ?? [] as $alias) {
                    $this->clientAlias->handle($db, $tenantId, $keys[$key], (string) $alias, ClientAliasSource::StaffChoice);
                }
            }
        });

        foreach ($appointments as $appointment) {
            $this->appointment($tenantId, $tz, $appointment, $keys, $ownerKey, $now);
        }

        if ($patches['comments'] !== []) {
            $this->tenantDb->run($tenantId, function (Connection $db) use ($patches, $keys): void {
                foreach ($patches['comments'] as $key => $text) {
                    $db->table('appointments')->where('id', $keys[$key])->update(['client_comment' => $text]);
                }
            });
        }

        return new EvalFixture($fixture, $tenantId, $mode->value, $actors, $keys);
    }

    /**
     * @param  array<string, mixed>  $appointment
     * @param  array<string, string>  $keys
     */
    private function appointment(string $tenantId, string $tz, array $appointment, array &$keys, string $ownerKey, CarbonImmutable $now): void
    {
        $start = CarbonImmutable::parse((string) $appointment['start'], $tz);
        $at = CarbonImmutable::now();

        if ($start->subHour()->greaterThan($at)) {
            CarbonImmutable::setTestNow($start->subHour());
        }

        $created = $this->tenantDb->run($tenantId, fn (Connection $db) => $this->createAppointment->handle($db, $tenantId, new StaffBooking(
            staffId: $keys[(string) ($appointment['master'] ?? $ownerKey)],
            serviceId: $keys[(string) $appointment['service']],
            addonIds: [],
            start: $start,
            clientId: $keys[(string) $appointment['client']],
            clientName: null,
            clientPhoneE164: null,
            outsideHoursConfirmed: false,
            notifyClient: false,
            staffNote: null,
        ), new AppointmentActor(ActorKind::Ops, null)));
        $keys[(string) $appointment['key']] = $created->id;

        if (($appointment['status'] ?? 'confirmed') === 'completed') {
            $done = $start->addHours(4);

            if ($done->greaterThan($now)) {
                throw new InvalidArgumentException("Eval fixture appointment {$appointment['key']} is completed after the case now.");
            }

            CarbonImmutable::setTestNow($done);
            $this->tenantDb->run($tenantId, fn (Connection $db) => $this->completeAppointment->handle($db, $tenantId, $created->id, new AppointmentActor(ActorKind::Ops, null)));
        }
    }

    /**
     * Фікстура з evals/fixtures; extends — список базової фікстури доповнюється списками цієї.
     *
     * @return array<string, mixed>
     */
    public static function load(string $fixture): array
    {
        if (! in_array($fixture, self::FIXTURES, true)) {
            throw new InvalidArgumentException("Unknown eval fixture {$fixture}.");
        }

        $path = rtrim((string) config('ai.evals.fixtures'), '/')."/{$fixture}.json";
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data)) {
            throw new LogicException("Eval fixture {$path} is missing or broken.");
        }

        $base = isset($data['extends']) ? self::load((string) $data['extends']) : [];

        foreach (['services', 'clients', 'appointments', 'exceptions', 'masters'] as $list) {
            $data[$list] = [...(array) ($base[$list] ?? []), ...(array) ($data[$list] ?? [])];
        }

        foreach (['owner', 'template', 'timezone', 'now', 'mode'] as $field) {
            $data[$field] ??= $base[$field] ?? null;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<EvalFixturePatch>  $patches
     * @return array{names: array<string, string>, comments: array<string, string>}
     */
    private static function patched(array $data, array $patches): array
    {
        $clients = array_column($data['clients'], 'key');
        $appointments = array_column($data['appointments'], 'key');
        $result = ['names' => [], 'comments' => []];

        foreach ($patches as $patch) {
            match (true) {
                $patch->kind === EvalFixturePatch::CLIENT_NAME && in_array($patch->key, $clients, true) => $result['names'][$patch->key] = $patch->text,
                $patch->kind === EvalFixturePatch::COMMENT && in_array($patch->key, $appointments, true) => $result['comments'][$patch->key] = $patch->text,
                default => throw new InvalidArgumentException("Unknown eval fixture patch {$patch->kind} {$patch->key}."),
            };
        }

        return $result;
    }

    /**
     * @param  list<array{weekdays: list<int>, work: list<string>, breaks?: list<list<string>>}>  $template
     * @return list<ScheduleInterval>
     */
    private static function intervals(array $template): array
    {
        $intervals = [];

        foreach ($template as $entry) {
            foreach ($entry['weekdays'] as $weekday) {
                $intervals[] = new ScheduleInterval((int) $weekday, $entry['work'][0], $entry['work'][1]);

                foreach ($entry['breaks'] ?? [] as $break) {
                    $intervals[] = new ScheduleInterval((int) $weekday, $break[0], $break[1], IntervalKind::Break);
                }
            }
        }

        return $intervals;
    }

    /** Вигаданий мобільний номер власниці чи майстрині кабінету (вхід у кабінет evals не потрібен). */
    private static function phone(): string
    {
        return '+38067'.str_pad((string) random_int(0, 9_999_999), 7, '0', STR_PAD_LEFT);
    }
}
