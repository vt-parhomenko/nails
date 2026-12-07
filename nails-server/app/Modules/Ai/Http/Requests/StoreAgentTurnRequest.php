<?php

namespace App\Modules\Ai\Http\Requests;

use App\Modules\Ai\Data\NewMasterTurn;
use App\Modules\Ai\Enums\AgentTurnInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/agent/turns (арх. 8.5.1, крок 2; задача 1.5.5): multipart (аудіо) або JSON (текст). context у multipart
 * можна передати полями context[screen]… або JSON-рядком.
 */
final class StoreAgentTurnRequest extends FormRequest
{
    /** Найбільший файл аудіо, КБ (2 MB, арх. 8.3). */
    public const int MAX_AUDIO_KB = 2048;

    /** Найдовший текст команди. */
    public const int MAX_TEXT = 2000;

    protected function prepareForValidation(): void
    {
        $context = $this->input('context');

        if (is_string($context) && $context !== '') {
            $decoded = json_decode($context, true);
            $this->merge(['context' => is_array($decoded) ? $decoded : $context]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Ідентифікатор команди на пристрої (UUIDv7): повтор із тим самим значенням не створює другого ходу (арх. 7.8). */
            'client_turn_id' => ['required', 'uuid'],
            /** Як надійшла команда: аудіо для розпізнавання на сервері, текст вбудованого розпізнавання Android чи набраний текст. */
            'input' => ['required', Rule::enum(AgentTurnInput::class)],
            /** Аудіо команди (лише `voice_server`): M4A (AAC) до 2 МБ і 60 секунд. */
            'audio' => ['required_if:input,voice_server', 'prohibited_unless:input,voice_server', 'file', 'max:'.self::MAX_AUDIO_KB],
            /** Тривалість аудіо за даними пристрою, мс (сервер бере тривалість із самого файлу, якщо може). */
            'audio_duration_ms' => ['nullable', 'integer', 'between:1,61000'],
            /** Текст команди (`voice_device`, `text`). */
            'text' => ['required_unless:input,voice_server', 'prohibited_if:input,voice_server', 'string', 'max:'.self::MAX_TEXT],
            /** Що відкрито в застосунку: екран, дата дня, запис, клієнт, майстер — для «цей запис», «на цей день». */
            'context' => ['nullable', 'array:screen,date,appointment_id,client_id,staff_id'],
            'context.screen' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'context.date' => ['nullable', 'date_format:Y-m-d'],
            'context.appointment_id' => ['nullable', 'uuid'],
            'context.client_id' => ['nullable', 'uuid'],
            'context.staff_id' => ['nullable', 'uuid'],
            /** Час на пристрої (ISO 8601) — лише для журналу: «зараз» сервер бере своє. */
            'client_now' => ['nullable', 'date'],
            /** Хід, розпізнаний текст якого майстер виправив («Виправити»): пара «було → стало» зберігається. */
            'corrects_turn_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        /** @var array<string, string> */
        return (array) __('agent.attributes');
    }

    public function turn(): NewMasterTurn
    {
        $input = AgentTurnInput::from((string) $this->validated('input'));
        $file = $this->file('audio');
        $context = (array) ($this->validated('context') ?? []);
        $context = array_filter([
            'screen' => $context['screen'] ?? null,
            'date' => $context['date'] ?? null,
            'appointment_id' => isset($context['appointment_id']) ? strtolower((string) $context['appointment_id']) : null,
            'client_id' => isset($context['client_id']) ? strtolower((string) $context['client_id']) : null,
            'staff_id' => isset($context['staff_id']) ? strtolower((string) $context['staff_id']) : null,
            'client_now' => $this->validated('client_now'),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return new NewMasterTurn(
            clientTurnId: strtolower((string) $this->validated('client_turn_id')),
            input: $input,
            context: $context,
            text: $input === AgentTurnInput::VoiceServer ? null : (string) $this->validated('text'),
            audio: $file instanceof UploadedFile ? (string) $file->get() : null,
            audioMime: $file instanceof UploadedFile ? self::mime($file) : null,
            audioDurationMs: is_numeric($this->validated('audio_duration_ms')) ? (int) $this->validated('audio_duration_ms') : null,
            correctsTurnId: is_string($this->validated('corrects_turn_id')) ? strtolower((string) $this->validated('corrects_turn_id')) : null,
        );
    }

    /**
     * MIME аудіо: визначений за вмістом, якщо його приймає STT (MPEG-4 — audio/mp4), інакше заявлений застосунком.
     */
    private static function mime(UploadedFile $file): string
    {
        $allowed = array_map('strval', (array) config('ai.voice.mime_types', []));
        $detected = (string) $file->getMimeType();
        $detected = $detected === 'video/mp4' ? 'audio/mp4' : $detected;

        foreach ([$detected, (string) $file->getClientMimeType()] as $candidate) {
            if (in_array($candidate, $allowed, true)) {
                return $candidate;
            }
        }

        return $detected;
    }
}
