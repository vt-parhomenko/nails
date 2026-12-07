<?php

namespace App\Modules\Messaging\Exceptions;

use RuntimeException;

/** Вебхук не пройшов перевірку справжності (секрет, підпис). HTTP — 401, у inbound_events нічого не пишеться. */
final class WebhookRejected extends RuntimeException {}
