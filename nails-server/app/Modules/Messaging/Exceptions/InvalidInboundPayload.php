<?php

namespace App\Modules\Messaging\Exceptions;

use RuntimeException;

/**
 * Вхідна подія не того формату. У вебхуку — 400; у задачі обробки — подія позначається помилкою invalid_payload без
 * повторів. Повідомлення не містить вмісту події (там ПД).
 */
final class InvalidInboundPayload extends RuntimeException {}
