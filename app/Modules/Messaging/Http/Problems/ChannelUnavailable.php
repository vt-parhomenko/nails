<?php

namespace App\Modules\Messaging\Http\Problems;

use App\Modules\Messaging\Exceptions\ReplyChannelUnavailable;
use App\Platform\Http\Problems\ApiProblem;

/**
 * 422 channel_unavailable (арх. 7.11; задача 2.1.3): відповісти клієнтці цим каналом зараз не можна — клієнтка
 * заблокувала бота, бота відключено, SMS ще немає. Розширення: `channel` і `reason` (ті самі коди, що в
 * `reply_channels` розмови). Нічого не надіслано й не записано.
 */
final class ChannelUnavailable extends ApiProblem
{
    public const int STATUS = 422;

    public const string CODE = 'channel_unavailable';

    public function __construct(ReplyChannelUnavailable $e)
    {
        $key = "conversations.unavailable.{$e->reason}";

        parent::__construct(self::STATUS, self::CODE,
            detail: (string) __(trans()->has($key) ? $key : 'conversations.unavailable.default'),
            extensions: ['channel' => $e->channel->value, 'reason' => $e->reason]);
    }
}
