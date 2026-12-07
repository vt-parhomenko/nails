<?php

namespace App\Modules\Messaging\Http\Resources;

use App\Modules\Messaging\Data\MessageView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * Повідомлення в стрічці розмови (GET/POST /conversations/{id}/messages, арх. 7.4; задача 2.1.3). Моменти — у зсуві
 * часового поясу тенанта. Файлів і зовнішніх id каналу немає: голосове — тривалість і розшифровка (з 2.5.5).
 *
 * @property-read MessageView|stdClass $resource рядок сторінки (курсор) або саме подання
 */
final class MessageResource extends JsonResource
{
    public function __construct(private readonly MessageView $message, private readonly string $timezone, ?stdClass $row = null)
    {
        parent::__construct($row ?? $message);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $message = $this->message;

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversationId,
            /** `in` — від клієнтки, `out` — клієнтці. */
            'direction' => $message->direction->value,
            /** Хто написав: `client` — клієнтка, `agent` — AI-помічник, `staff` — майстер, `system` — автоматичне повідомлення. */
            'author' => $message->author->value,
            /** Ім'я майстра для `staff` (у студії — хто саме відповів), інакше `null`. */
            'author_name' => $message->authorName,
            /** Відповів той, хто дивиться. */
            'is_mine' => $message->isMine,
            /** `text`, `voice` — голосове, `attachment` — фото чи файл (лише опис), `contact` — контакт, `start` — клієнтка натиснула Start у боті. */
            'kind' => $message->kind->value,
            /** Текст або `null` (голосове без підпису, контакт, вкладення). */
            'body' => $message->body,
            /** Розшифровка голосового (з 2.5.5) або `null` — «прослухайте самі». */
            'transcript' => $message->transcript,
            /** Вкладення: вид (`voice`, …) і тривалість голосового в секундах. */
            'attachments' => collect($message->attachments)->map(fn (array $attachment): array => [
                'kind' => $attachment['kind'],
                'duration_s' => $attachment['duration_s'],
            ])->values()->all(),
            /** Контакт, яким поділилася клієнтка: телефон E.164 і чи це її власний номер (тоді він підтверджений). */
            'contact' => $message->contact === null ? null : [
                'phone' => $message->contact['phone'],
                'own' => $message->contact['own'],
            ],
            /**
             * Доставка вихідного: `pending` — надсилається, `sent` — надіслано, `delivered` — доставлено (SMS), `failed` —
             * не вдалося (причина — `error`); у вхідних — `null`.
             */
            'delivery_status' => $message->deliveryStatus?->value,
            /** Чому не доставлено: `bot_blocked` — клієнтка заблокувала бота, `not_started`, `account_unavailable`, `send_failed`… */
            'error' => $message->error,
            /** @format date-time */
            'created_at' => $message->createdAt->setTimezone($this->timezone)->toIso8601String(),
        ];
    }
}
