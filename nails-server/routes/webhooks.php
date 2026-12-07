<?php

use App\Modules\Messaging\Http\Controllers\ChannelWebhookController;
use App\Platform\Http\RoutePatterns;
use Illuminate\Support\Facades\Route;

/*
 * Вебхуки каналів (арх. 7.6, 13.1; задача 2.1.1), хост api.example.ua; без сесії, cookies, CSRF і автентифікації —
 * справжність перевіряє драйвер каналу (секрет вебхука Telegram), тенант — tenant.channel_account за uuid акаунта
 * (channel_account_route(), коротка транзакція на запит: відповідь ≥ 400 нічого не пише). Помилки — problem+json.
 *
 * /webhooks/telegram/{uuid} і /webhooks/viber/{uuid}: канал без драйвера (config/channels.php) — 404. TurboSMS
 * (/webhooks/turbosms/{secret}, 2.2.2) і Meta (/webhooks/meta, етап 4) мають власні маршрути.
 */
Route::post('webhooks/{channel}/{account}', ChannelWebhookController::class)
    ->where(['channel' => 'telegram|viber', 'account' => RoutePatterns::UUID])
    ->middleware('tenant.channel_account')
    ->name('webhooks.channel');
