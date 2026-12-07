<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Platform\Support\PhoneNumber;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_booking (арх. 8.5.3, 8.5.5, 8.5.7 сценарії 3–4) → пункт create_appointment. Клієнтка: {ref} — обрана;
 * {candidates} — кілька кандидаток, вибір у картці (майстер обирає сам, арх. 8.5.5 п. 6); {ref, candidates} — закріплена
 * розмовна назва обрана заздалегідь, поруч «Інша Олена? (N)»; {new: {name, phone?}} — нова. spoken_name — як майстер
 * назвала клієнтку («Лена»): вибір у картці запам'ятається як розмовна назва. replaces_appointment_ref — запис, який
 * цей замінює (propose_cancel того самого ходу): обидва пункти в одній атомарній групі.
 */
final class ProposeBookingTool extends ProposalTool
{
    public function __construct(ToolKit $kit, private readonly ClientDirectory $clients)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'propose_booking';
    }

    public function description(): string
    {
        return 'Запропонувати новий запис (майстер підтвердить у картці). client: {ref} — одна клієнтка; {candidates: [c_ref…]} — кілька підходять, майстер обере в картці; {ref, candidates} — pinned-кандидатка обрана, решта поруч; {new: {name, phone?}} — нова клієнтка. Послуга — service_refs (основна чи комбо першою). Якщо запис замінює скасований у цьому ж ході — replaces_appointment_ref. spoken_name — як майстер назвала клієнтку.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client' => $schema->object([
                'ref' => $schema->string()->description('c_ref обраної клієнтки'),
                'candidates' => $schema->array()->items($schema->string())->description('c_ref кандидаток на вибір'),
                'new' => $schema->object([
                    'name' => $schema->string()->required(),
                    'phone' => $schema->string()->description('Телефон, якщо майстер його назвала'),
                ]),
            ])->required(),
            'date' => $schema->string()->description('Дата YYYY-MM-DD')->required(),
            'time' => $schema->string()->description('Час початку HH:MM (24 год)')->required(),
            'service_refs' => $schema->array()->items($schema->string())->description('ref послуг: основна чи комбо першою, далі додаткові')->required(),
            'master_ref' => $schema->string()->description('ref майстра студії; лише для власниці студії'),
            'spoken_name' => $schema->string()->description('Як майстер назвала клієнтку («Лена», «Надя»)'),
            'replaces_appointment_ref' => $schema->string()->description('a_ref запису, який цей замінює (скасування в тому самому плані)'),
            'note' => $schema->string()->description('Нотатка майстра до запису'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_booking');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $staffId = (string) $this->staffFor($db, $arguments);
        $date = (string) $this->date($arguments, 'date');
        $time = (string) $this->time($arguments, 'time');
        $serviceIds = $this->serviceIds($db, $arguments['service_refs'] ?? null);

        if ($serviceIds === []) {
            throw new ToolError('service_required', (string) __('agent.tools.service_required'));
        }

        $client = $this->client($db, is_array($arguments['client'] ?? null) ? $arguments['client'] : []);
        $replaces = null;
        $group = '';

        if (isset($arguments['replaces_appointment_ref']) && $arguments['replaces_appointment_ref'] !== '') {
            $replaces = $this->appointment($db, $arguments['replaces_appointment_ref'])->id;

            foreach ($this->kit->plan->current($db)?->visibleItems() ?? [] as $item) {
                if ($item->type === PlanItemType::CancelAppointment && $item->stringParam('appointment_id') === $replaces) {
                    $group = $item->groupKey;
                }
            }
        }

        return [new PlanItem(null, 0, $group, PlanItemType::CreateAppointment, array_filter([
            'staff_id' => $staffId,
            'service_id' => $serviceIds[0],
            'addon_ids' => array_slice($serviceIds, 1),
            'start' => $this->dates()->at($date, $time)->setTimezone($this->ctx()->timezone())->toIso8601String(),
            'client' => $client,
            'alias' => self::string($arguments, 'spoken_name', 60),
            'note' => self::string($arguments, 'note', 1000),
            'replaces' => $replaces,
        ], static fn (mixed $value): bool => $value !== null))];
    }

    /**
     * @param  array<string, mixed>  $client
     * @return array<string, mixed>
     */
    private function client(Connection $db, array $client): array
    {
        $member = $this->ctx()->member;
        $visible = function (mixed $ref) use ($db, $member): string {
            $id = $this->resolve($db, AgentRefType::Client, $ref);

            return $this->clients->visibleTo($member, $id) !== null ? $id : throw ToolError::unknownRef($ref);
        };

        if (is_array($client['new'] ?? null)) {
            $name = self::string($client['new'], 'name', 120) ?? throw ToolError::invalid('client.new.name is required');
            $phone = self::string($client['new'], 'phone', 30);
            $normalized = $phone === null ? null : PhoneNumber::normalizeUa($phone);

            if ($phone !== null && $normalized === null) {
                throw ToolError::invalid('client.new.phone is not a Ukrainian phone number');
            }

            return ['new' => array_filter(['name' => $name, 'phone' => $normalized], static fn (mixed $v): bool => $v !== null)];
        }

        $candidates = array_values(array_unique(array_map($visible, array_values((array) ($client['candidates'] ?? [])))));
        $id = isset($client['ref']) && $client['ref'] !== '' ? $visible($client['ref']) : null;

        if ($id === null && count($candidates) === 1) {
            [$id, $candidates] = [$candidates[0], []];
        }

        if ($id !== null && $candidates !== [] && ! in_array($id, $candidates, true)) {
            array_unshift($candidates, $id);
        }

        return match (true) {
            $id !== null && $candidates === [] => ['id' => $id],
            $id !== null => ['id' => $id, 'candidates' => $candidates],
            $candidates !== [] => ['candidates' => $candidates],
            default => throw ToolError::invalid('client: ref, candidates or new is required'),
        };
    }
}
