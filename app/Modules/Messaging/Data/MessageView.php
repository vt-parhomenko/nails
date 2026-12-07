<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\MessageAuthor;
use App\Modules\Messaging\Enums\MessageDeliveryStatus;
use App\Modules\Messaging\Enums\MessageDirection;
use App\Modules\Messaging\Enums\MessageKind;
use Carbon\CarbonImmutable;

/**
 * Повідомлення в стрічці розмови для API майстра (задача 2.1.3): хто написав (клієнтка, помічник, майстер, система),
 * що (текст, голосове з розшифровкою, вкладення описом, контакт), статус доставки вихідного. Файлів і зовнішніх id
 * каналу тут немає.
 */
final readonly class MessageView
{
    /**
     * @param  list<array{kind: string, duration_s: int|null}>  $attachments
     * @param  array{phone: string|null, own: bool}|null  $contact
     */
    public function __construct(
        public string $id,
        public string $conversationId,
        public MessageDirection $direction,
        public MessageAuthor $author,
        public ?string $authorStaffId,
        public ?string $authorName,
        public bool $isMine,
        public MessageKind $kind,
        public ?string $body,
        public ?string $transcript,
        public array $attachments,
        public ?array $contact,
        public ?MessageDeliveryStatus $deliveryStatus,
        public ?string $error,
        public CarbonImmutable $createdAt,
    ) {}
}
