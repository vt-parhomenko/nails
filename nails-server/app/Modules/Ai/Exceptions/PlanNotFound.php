<?php

namespace App\Modules\Ai\Exceptions;

use RuntimeException;

/** Плану чи пункту немає серед планів користувача (чужий — теж, 404). */
final class PlanNotFound extends RuntimeException {}
