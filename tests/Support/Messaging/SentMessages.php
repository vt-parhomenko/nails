<?php

namespace Tests\Support\Messaging;

use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Messaging\Data\OutgoingMessage;
use App\Modules\Messaging\Data\SendResult;
use App\Modules\Messaging\Enums\SendStatus;

/**
 * Що «надіслав» FakeChannelDriver (задача 2.1.3): повідомлення й кому, а також сценарій відповідей драйвера — черга
 * результатів (порожня — «надіслано» з id fake-<ключ>). Реєструється в контейнері Channels::useFakeDriver().
 */
final class SentMessages
{
    /** @var list<array{message: OutgoingMessage, to: ChannelIdentityView}> */
    public array $sent = [];

    /** @var list<SendResult> */
    private array $script = [];

    private ?SendResult $always = null;

    /** Наступні відповіді драйвера по черзі. */
    public function then(SendResult ...$results): self
    {
        array_push($this->script, ...$results);

        return $this;
    }

    /** Ця відповідь на кожну спробу. */
    public function always(SendResult $result): self
    {
        $this->always = $result;

        return $this;
    }

    public function record(OutgoingMessage $message, ChannelIdentityView $to): SendResult
    {
        $this->sent[] = ['message' => $message, 'to' => $to];

        return array_shift($this->script) ?? $this->always ?? new SendResult(SendStatus::Sent, 'fake-'.$message->idempotencyKey);
    }

    /** @return list<string> */
    public function texts(): array
    {
        return array_map(static fn (array $sent): string => $sent['message']->text, $this->sent);
    }
}
