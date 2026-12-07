<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Actions\CancelAgentTurn;
use App\Modules\Ai\Actions\StartMasterTurn;
use App\Modules\Ai\Data\AgentTurn;
use App\Modules\Ai\Exceptions\VoiceInputRejected;
use App\Modules\Ai\Http\Problems\AiDailyLimit;
use App\Modules\Ai\Http\Problems\CreditsExhausted;
use App\Modules\Ai\Http\Requests\StoreAgentTurnRequest;
use App\Modules\Ai\Http\Resources\AgentTurnResource;
use App\Modules\Ai\Jobs\RunMasterTurn;
use App\Modules\Ai\Support\AgentTurnRows;
use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Ходи агента майстра (арх. 7.4, 8.5.1; задача 1.5.5): POST /agent/turns — довгий маршрут tenant.manual (аудіо до 2 MB,
 * перевірка кредитів поза транзакцією), GET /agent/turns/{id} і POST /agent/turns/{id}/cancel — у транзакції запиту.
 * Хід бачить і скасовує лише той, хто його почав.
 */
#[Group('Agent')]
final class AgentTurnController
{
    /** Найгірша оцінка першого кроку для перевірки кредитів до ходу: вхідних токенів промпту [П]. */
    private const int INTAKE_PROMPT_TOKENS = 4000;

    /**
     * Нова команда агенту.
     *
     * Голос (`input = voice_server`, multipart з `audio`: M4A до 2 МБ і 60 с), текст вбудованого розпізнавання Android
     * (`voice_device`) чи набраний текст (`text`). Відповідь — 202 з ходом у стані `queued`; перебіг і результат
     * приходять подіями `turn.*` у топік користувача Mercure, а після перепідключення — у `GET /agent/turns/{id}`.
     * Повтор із тим самим `client_turn_id` повертає той самий хід. Нова команда скасовує попередню, що ще триває.
     * Кредити AI вичерпано — 402 `credits_exhausted`, денний ліміт — 429 `ai_daily_limit`: ручний інтерфейс працює далі.
     *
     * @throws ValidationException
     * @throws CreditsExhausted
     * @throws AiDailyLimit
     */
    public function store(
        StoreAgentTurnRequest $request,
        MemberDirectory $members,
        TenantDb $db,
        CostMeter $meter,
        CostEstimator $estimator,
        StartMasterTurn $start,
        Dispatcher $bus,
        StaffAppointments $appointments,
        ClientDirectory $clients,
        TenantDirectory $tenants,
    ): JsonResponse {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $input = $request->turn();

        /** @var AgentTurn|null $existing */
        $existing = $db->run($member->tenantId, function (Connection $connection) use ($member, $input, $appointments, $clients, $tenants): ?AgentTurn {
            $id = $connection->table('agent_turns')->where('user_id', $member->userId)->where('client_turn_id', $input->clientTurnId)->value('id');

            if (is_string($id)) {
                return AgentTurnRows::find($connection, $id);
            }

            $this->checkContext($member, $input->context, $appointments, $clients, $tenants);

            return null;
        });

        if ($existing !== null) {
            return (new AgentTurnResource($existing))->response()->setStatusCode(202);
        }

        $this->checkCredits($member, $meter, $estimator);

        try {
            /** @var array{AgentTurn, bool} $started */
            $started = $db->run($member->tenantId, fn (Connection $connection): array => $start->handle($connection, $member, $input, CarbonImmutable::now()));
        } catch (VoiceInputRejected $e) {
            throw ValidationException::withMessages(['audio' => (string) __('agent.audio_rejected.'.$e->reason)]);
        }

        [$turn, $replayed] = $started;

        if (! $replayed) {
            $bus->dispatch(new RunMasterTurn($member->tenantId, $turn->id));
        }

        return (new AgentTurnResource($turn))->response()->setStatusCode(202);
    }

    /**
     * Хід агента.
     *
     * Стан і результат команди — те саме, що приходить подіями `turn.*`: розпізнаний текст, коротка відповідь, картка
     * відповіді, код помилки. Для відновлення після перепідключення чи повернення з фону. Чужий хід — 404.
     *
     * @throws NotFoundHttpException
     */
    public function show(string $turn, MemberDirectory $members, TenantDb $db): AgentTurnResource
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        return new AgentTurnResource($this->own($db, $member, $turn));
    }

    /**
     * Скасувати хід.
     *
     * Хід, що ще триває (`queued`, `transcribing`, `running`), стає `cancelled`: результату не буде. Завершений хід не
     * змінюється — відповідь та сама, що в `GET`. Чужий хід — 404.
     *
     * @throws NotFoundHttpException
     */
    public function cancel(string $turn, MemberDirectory $members, TenantDb $db, CancelAgentTurn $cancel): AgentTurnResource
    {
        $member = $members->current() ?? throw new AccessDeniedHttpException;

        return new AgentTurnResource($db->run($member->tenantId, function (Connection $connection) use ($member, $turn, $cancel): AgentTurn {
            $found = AgentTurnRows::findForUser($connection, $turn, $member->userId) ?? throw new NotFoundHttpException;
            $cancel->handle($connection, $found->id, CarbonImmutable::now());

            return AgentTurnRows::find($connection, $found->id) ?? throw new NotFoundHttpException;
        }));
    }

    private function own(TenantDb $db, Member $member, string $turnId): AgentTurn
    {
        return $db->run($member->tenantId, fn (Connection $connection): ?AgentTurn => AgentTurnRows::findForUser($connection, $turnId, $member->userId))
            ?? throw new NotFoundHttpException;
    }

    /**
     * Запис, клієнт і майстер контексту екрана — лише ті, яких учасник бачить (інакше 422: відповідь не повторює чужий
     * id, арх. 5.7).
     *
     * @param  array<string, mixed>  $context
     *
     * @throws ValidationException
     */
    private function checkContext(Member $member, array $context, StaffAppointments $appointments, ClientDirectory $clients, TenantDirectory $tenants): void
    {
        $errors = [];
        $appointment = $context['appointment_id'] ?? null;
        $client = $context['client_id'] ?? null;
        $staff = $context['staff_id'] ?? null;

        if (is_string($appointment) && ! $appointments->isVisibleTo($member, $appointment)) {
            $errors['context.appointment_id'] = (string) __('agent.context_unknown');
        }

        if (is_string($client) && $clients->visibleTo($member, $client) === null) {
            $errors['context.client_id'] = (string) __('agent.context_unknown');
        }

        if (is_string($staff) && (! $member->canSeeStaff($staff) || $tenants->staffMember($staff) === null)) {
            $errors['context.staff_id'] = (string) __('agent.context_unknown');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Кредити й денний ліміт AI — до ходу (арх. 8.5.1, крок 3): оцінка першого кроку LLM ролі (CostMeter::check поза
     * транзакцією; кожен справжній виклик потім ще раз перевіряє CostMeter::meter). Моделі немає в каталозі — пропускаємо:
     * хід відповість ai_unavailable.
     */
    private function checkCredits(Member $member, CostMeter $meter, CostEstimator $estimator): void
    {
        try {
            $estimate = $estimator->llm(
                array_values(array_map('strval', (array) config('ai.roles.master_agent.models', []))),
                self::INTAKE_PROMPT_TOKENS,
                (int) config('ai.roles.master_agent.max_tokens', 1024),
            );
            $meter->check($member->tenantId, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, $estimate));
        } catch (InsufficientCredits) {
            throw new CreditsExhausted;
        } catch (DailyAiLimitExceeded) {
            throw new AiDailyLimit;
        } catch (UsageCostUnknown) {
            return;
        }
    }
}
