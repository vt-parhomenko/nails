<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\SendStatus;

/**
 * Результат ChannelDriver::send() (арх. 9.1): статус, id повідомлення в каналі (для стрічки розмови й DLR), коли
 * повторити (429 retry_after) і код помилки без секретів.
 */
final readonly class SendResult
{
    public function __construct(
        public SendStatus $status,
        public ?string $externalMessageId = null,
        public ?int $retryAfterSeconds = null,
        public ?string $errorCode = null,
    ) {}
}
