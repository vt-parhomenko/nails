<?php

namespace App\Modules\Ai\Evals;

use App\Modules\Ai\OpenRouter\AdminClient;
use App\Modules\Ai\OpenRouter\OpenRouterAdminError;
use App\Modules\Ai\Support\AiDriver;
use Illuminate\Contracts\Cache\Repository;

/**
 * Ключ prod у середовищі eval недоступний (арх. 8.2, 8.10; задача 1.5.7). Evals ідуть лише на ключі nonprod (або на
 * заглушці без мережі), тож перед кейсом перевіряється:
 *
 * - OPENROUTER_KEY_NAME = nonprod;
 * - в оточенні немає хеша ключа prod (його знає лише продакшн);
 * - сам ключ: GET /api/v1/key → label має бути ai.evals.key_label (так замовник назвав ключ nonprod в OpenRouter, Z5).
 *   Відповідь кешується на 10 хв (за відбитком ключа), щоб не питати OpenRouter на кожен кейс.
 *
 * null — можна; інакше код причини для 503 ai_eval_not_allowed.
 */
final readonly class EvalKeyPolicy
{
    public function __construct(private AdminClient $admin, private Repository $cache) {}

    public function violation(): ?string
    {
        if (config('ai.driver') === AiDriver::STUB) {
            return null;
        }

        if (config('ai.openrouter.key_name') !== 'nonprod') {
            return 'key_name';
        }

        if (is_string(config('ai.openrouter.keys.prod.hash')) && config('ai.openrouter.keys.prod.hash') !== '') {
            return 'prod_key_hash';
        }

        $key = config('ai.providers.openrouter.key');

        if (! is_string($key) || $key === '') {
            return 'no_key';
        }

        /** @var string $label */
        $label = $this->cache->remember('ai-eval:key-label:'.substr(hash('sha256', $key), 0, 16), 600, function (): string {
            try {
                return (string) $this->admin->currentKey()->label;
            } catch (OpenRouterAdminError) {
                return '';
            }
        });

        return strcasecmp(trim($label), (string) config('ai.evals.key_label')) === 0 ? null : 'key_label';
    }
}
