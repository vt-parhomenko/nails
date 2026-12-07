<?php

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * Вартість не порахувати: немає ціни моделі в ai_models, тарифу в provider_prices чи курсу НБУ на дату (fx_rates).
 * Оцінка без ціни небезпечна (виклик пройшов би без перевірки ліміту), тож виклик не робиться.
 */
final class UsageCostUnknown extends RuntimeException {}
