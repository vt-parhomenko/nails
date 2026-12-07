<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Data\AgentTurn;
use App\Modules\Ai\Data\NewMasterTurn;
use App\Modules\Ai\Data\NewVoiceInput;
use App\Modules\Ai\Enums\AgentActor;
use App\Modules\Ai\Enums\AgentSurface;
use App\Modules\Ai\Enums\AgentTurnInput;
use App\Modules\Ai\Enums\AgentTurnStatus;
use App\Modules\Ai\Enums\AiFeedbackKind;
use App\Modules\Ai\Exceptions\VoiceInputRejected;
use App\Modules\Ai\Support\AgentTurnRows;
use App\Modules\Identity\Data\Member;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

/**
 * Прийняти команду агенту майстра (POST /agent/turns, арх. 8.5.1 крок 3; задача 1.5.5) — у транзакції тенанта, під
 * lock-ом користувача (TenantLocks::agentTurns):
 * 1. той самий client_turn_id цього користувача — повертаємо наявний хід (повтор при обриві не створює дублів, арх. 7.8);
 * 2. активний хід користувача скасовується: один активний хід на користувача («нова команда скасовує попередню, якщо та
 *    ще не дала план», арх. 8.5.1). Хід дає план лише завершившись (plan_id ставить фіналізація, 1.5.6), тож активний —
 *    ще без плану: його чернетку відкидає сама задача ходу. Хід, що вже дав план, не скасовується: план лишається
 *    відкритим, і нова команда в тій самій сесії його уточнює;
 * 3. сесія — остання сесія користувача, якщо пауза менша за ai.master.session_minutes (10 хв [П]), інакше нова;
 * 4. хід зі status = queued; аудіо — StoreVoiceInput (приватний диск, voice_inputs; відмова — VoiceInputRejected, відкат
 *    транзакції видаляє файл), текст вбудованого розпізнавання — RecordDeviceTranscript;
 * 5. «Виправити» (corrects_turn_id): виправлений текст — у voice_inputs.corrected_text того ходу й ai_feedback
 *    (transcript_corrected: «було → стало», 1.5.6).
 *
 * Задачу RunMasterTurn ставить викликач після коміту. Кредити й денний ліміт AI перевіряє викликач до транзакції
 * (CostMeter::check поза транзакцією).
 */
final readonly class StartMasterTurn
{
    public function __construct(
        private TenantLocks $locks,
        private StoreVoiceInput $storeVoice,
        private RecordDeviceTranscript $recordDevice,
        private RecordAiFeedback $feedback,
    ) {}

    /**
     * @return array{AgentTurn, bool} хід і чи це повтор того самого client_turn_id
     *
     * @throws VoiceInputRejected
     */
    public function handle(Connection $db, Member $member, NewMasterTurn $input, CarbonImmutable $now): array
    {
        $this->locks->agentTurns($db, $member->userId);

        $existing = $db->table('agent_turns')
            ->where('user_id', $member->userId)
            ->where('client_turn_id', $input->clientTurnId)
            ->value('id');

        if (is_string($existing)) {
            return [AgentTurnRows::find($db, $existing) ?? throw new LogicException('A turn disappeared.'), true];
        }

        $at = AgentTurnRows::at($now);
        $db->table('agent_turns')
            ->where('user_id', $member->userId)
            ->where('actor', AgentActor::MasterAgent->value)
            ->whereIn('status', array_map(static fn (AgentTurnStatus $s): string => $s->value, AgentTurnStatus::active()))
            ->whereNull('plan_id')
            ->update(['status' => AgentTurnStatus::Cancelled->value, 'finished_at' => $at, 'updated_at' => $at]);

        $sessionId = $this->session($db, $member, $now);
        $turnId = (string) Str::uuid7();
        $text = $input->text === null ? null : trim($input->text);

        $db->table('agent_turns')->insert([
            'id' => $turnId,
            'tenant_id' => $member->tenantId,
            'actor' => AgentActor::MasterAgent->value,
            'session_id' => $sessionId,
            'user_id' => $member->userId,
            'staff_id' => $member->staffId,
            'client_turn_id' => $input->clientTurnId,
            'input_type' => $input->input->value,
            'context' => json_encode((object) $input->context, JSON_UNESCAPED_UNICODE),
            'transcript' => $input->input === AgentTurnInput::VoiceServer ? null : $text,
            'status' => AgentTurnStatus::Queued->value,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        match ($input->input) {
            AgentTurnInput::VoiceServer => $this->storeVoice->handle($db, new NewVoiceInput(
                $member->tenantId,
                (string) $input->audio,
                (string) $input->audioMime,
                $input->audioDurationMs,
                $turnId,
            ), $now),
            AgentTurnInput::VoiceDevice => $this->recordDevice->handle($db, $member->tenantId, (string) $text, $turnId, $now),
            AgentTurnInput::Text => null,
        };

        if ($input->correctsTurnId !== null && $text !== null && $text !== '') {
            $this->correct($db, $member, $input->correctsTurnId, $text, $now);
        }

        return [AgentTurnRows::find($db, $turnId) ?? throw new LogicException('The new turn is not visible.'), false];
    }

    private function session(Connection $db, Member $member, CarbonImmutable $now): string
    {
        $since = $now->subMinutes(max(1, (int) config('ai.master.session_minutes', 10)));
        $at = AgentTurnRows::at($now);
        $sessionId = $db->table('agent_sessions')
            ->where('user_id', $member->userId)
            ->where('staff_id', $member->staffId)
            ->where('surface', AgentSurface::App->value)
            ->where('last_activity_at', '>=', AgentTurnRows::at($since))
            ->orderByDesc('last_activity_at')
            ->value('id');

        if (is_string($sessionId)) {
            $db->table('agent_sessions')->where('id', $sessionId)->update(['last_activity_at' => $at]);

            return $sessionId;
        }

        $sessionId = (string) Str::uuid7();
        $db->table('agent_sessions')->insert([
            'id' => $sessionId,
            'tenant_id' => $member->tenantId,
            'user_id' => $member->userId,
            'staff_id' => $member->staffId,
            'surface' => AgentSurface::App->value,
            'last_activity_at' => $at,
            'created_at' => $at,
        ]);

        return $sessionId;
    }

    /**
     * Текст, яким майстер виправив розпізнану команду (арх. 8.5.1, крок 5): лише свій хід із голосом.
     */
    private function correct(Connection $db, Member $member, string $turnId, string $text, CarbonImmutable $now): void
    {
        $transcript = $db->table('agent_turns')->where('id', $turnId)->where('user_id', $member->userId)->first(['transcript']);

        if ($transcript === null) {
            return;
        }

        $db->table('voice_inputs')
            ->where('turn_id', $turnId)
            ->update(['corrected_text' => mb_substr($text, 0, 5000), 'updated_at' => AgentTurnRows::at($now)]);
        $this->feedback->handle($db, $member->tenantId, AiFeedbackKind::TranscriptCorrected, [
            'before' => $transcript->transcript,
            'after' => mb_substr($text, 0, 5000),
        ], turnId: $turnId, userId: $member->userId);
    }
}
