<?php

/*
 * Канали зв'язку з клієнтами (арх. 13; задача 2.1.1).
 *
 * secrets — шифрування секретів каналів (токени ботів) окремим ключем, не APP_KEY (арх. 13.2.1):
 * - CHANNEL_SECRETS_KEY — 32 випадкові байти в base64 (з префіксом «base64:» чи без), як APP_KEY; без нього застосунок
 *   не стартує (App\Platform\Security\ChannelSecretsKeyCheck). Згенерувати:
 *   php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"
 * - CHANNEL_SECRETS_PREVIOUS_KEYS — попередні ключі через кому на час ротації: новий ключ → сюди старий → деплой →
 *   channels:reencrypt-secrets → старий прибирається (арх. 13.2.1).
 *
 * drivers — драйвери каналів (App\Modules\Messaging\Contracts\ChannelDriver) за видом каналу: telegram, viber,
 * instagram, sms. Без драйвера канал вимкнено: вебхук відповідає 404, вхідні події не розбираються. Telegram
 * підключить задача 2.3.3, TurboSMS — 2.2.1; у тестах — фейковий драйвер (tests/Support/Messaging).
 */
return [
    'secrets' => [
        'key' => env('CHANNEL_SECRETS_KEY'),
        'previous_keys' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CHANNEL_SECRETS_PREVIOUS_KEYS', '')),
        ), fn (string $key): bool => $key !== '')),
    ],

    'drivers' => [],
];
