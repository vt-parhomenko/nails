<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Data\RequestPlan;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use App\Modules\Billing\Contracts\ModelCatalog;
use App\Modules\Billing\Data\AiModelInfo;
use App\Modules\Billing\Enums\AiModelKind;
use InvalidArgumentException;

/**
 * Параметри запиту ролі з можливостей моделей (арх. 8.2). Роль надсилає лише ті параметри, які підтримує хоча б один
 * доступний ZDR-ендпоінт кожної моделі ланцюжка (з «лише ZDR» — без Safety Retention), тож require_parameters: true не
 * лишить ланцюжок без ендпоінта:
 * - обов'язкові (ai.roles.*.required: tools, tool_choice; response_format, structured_outputs) — інакше ланцюжок
 *   непридатний (ModelChainUnavailable);
 * - обмеження виходу — max_tokens, а якщо його не підтримує весь ланцюжок, — max_completion_tokens;
 * - бажані (ai.roles.*.optional: reasoning, seed) — лише коли весь ланцюжок їх підтримує разом з обов'язковими.
 * temperature, top_p та інші параметри семплінгу не надсилаються ніколи (конфіг з ними відхиляється).
 *
 * Каталог — Billing\Contracts\ModelCatalog (ai_models; у CI — знімок, ai:check-model-params --snapshot).
 */
final readonly class RequestParams
{
    public const array TOKEN_PARAMETERS = ['max_tokens', 'max_completion_tokens'];

    /** Параметри семплінгу: їх не підтримують стартові моделі, а без require_parameters вони мовчки ігноруються. */
    public const array FORBIDDEN = ['temperature', 'top_p', 'top_k', 'min_p', 'top_a', 'frequency_penalty', 'presence_penalty', 'repetition_penalty'];

    public function __construct(private ModelCatalog $catalog) {}

    /**
     * @param  list<string>  $models
     *
     * @throws ModelChainUnavailable
     */
    public function plan(AiRole $role, array $models): RequestPlan
    {
        $config = self::roleConfig($role);
        $endpoints = $this->endpoints($role, $models, AiModelKind::Llm);

        foreach (self::TOKEN_PARAMETERS as $tokenParameter) {
            $parameters = [...$config['required'], $tokenParameter];

            if (! self::chainSupports($endpoints, $parameters)) {
                continue;
            }

            foreach ($config['optional'] as $optional) {
                if (self::chainSupports($endpoints, [...$parameters, $optional])) {
                    $parameters[] = $optional;
                }
            }

            return new RequestPlan(
                role: $role,
                models: $models,
                parameters: $parameters,
                tokenParameter: $tokenParameter,
                maxTokens: $config['max_tokens'],
                reasoningEffort: $config['reasoning_effort'],
                seed: in_array('seed', $parameters, true) ? config()->integer('ai.seed') : null,
                maxPrice: $config['max_price'],
            );
        }

        $problems = [];

        foreach ($endpoints as $model => $modelEndpoints) {
            $best = self::bestMissing($modelEndpoints, $config['required']);

            if ($best !== []) {
                $problems[] = (string) __('ai.params.missing', ['model' => $model, 'parameters' => implode(', ', $best)]);
            }
        }

        if ($problems === []) {
            $problems[] = (string) __('ai.params.no_common_token_limit', ['models' => implode(', ', $models)]);
        }

        throw new ModelChainUnavailable($role->value, $problems);
    }

    /**
     * Параметри STT, які можна надіслати моделі (арх. 8.3): ті, що є в усіх її доступних ZDR-ендпоінтах (у STT немає
     * require_parameters, а непідтримуваний keyterms чи verbose_json OpenRouter відхиляє з 400).
     *
     * @return list<string>
     *
     * @throws ModelChainUnavailable
     */
    public function sttParameters(string $model): array
    {
        $endpoints = $this->endpoints(null, [$model], AiModelKind::Stt)[$model];
        $common = null;

        foreach ($endpoints as $endpoint) {
            $common = $common === null ? $endpoint['supported_parameters'] : array_values(array_intersect($common, $endpoint['supported_parameters']));
        }

        return array_values(array_diff($common ?? [], self::FORBIDDEN));
    }

    /**
     * Доступні ZDR-ендпоінти кожної моделі (модель => ендпоінти); невідома модель, інший вид або без ендпоінтів — проблема.
     *
     * @param  list<string>  $models
     * @return array<string, list<array{supported_parameters: list<string>}>>
     *
     * @throws ModelChainUnavailable
     */
    private function endpoints(?AiRole $role, array $models, AiModelKind $kind): array
    {
        $allowSafetyRetention = config()->boolean('ai.openrouter.allow_safety_retention');
        $endpoints = [];
        $problems = [];

        if ($models === []) {
            $problems[] = (string) __('ai.params.empty_chain');
        }

        foreach ($models as $model) {
            $info = $this->catalog->model($model);

            if (! $info instanceof AiModelInfo) {
                $problems[] = (string) __('ai.params.unknown_model', ['model' => $model]);

                continue;
            }

            if ($info->kind !== $kind) {
                $problems[] = (string) __('ai.params.wrong_kind', ['model' => $model, 'kind' => $kind->value]);

                continue;
            }

            $routable = $info->routableEndpoints($allowSafetyRetention);

            if ($routable === []) {
                $problems[] = (string) __($info->zdr() ? 'ai.params.safety_retention_only' : 'ai.params.no_zdr', ['model' => $model]);

                continue;
            }

            $endpoints[$model] = $routable;
        }

        if ($problems !== []) {
            throw new ModelChainUnavailable($role === null ? 'stt' : $role->value, $problems);
        }

        return $endpoints;
    }

    /**
     * @param  array<string, list<array{supported_parameters: list<string>}>>  $endpoints
     * @param  list<string>  $parameters
     */
    private static function chainSupports(array $endpoints, array $parameters): bool
    {
        foreach ($endpoints as $modelEndpoints) {
            if (self::bestMissing($modelEndpoints, $parameters) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Чого бракує найкращому ендпоінту моделі серед $parameters і обох варіантів обмеження виходу ([] — є ендпоінт з усім).
     *
     * @param  list<array{supported_parameters: list<string>}>  $endpoints
     * @param  list<string>  $parameters
     * @return list<string>
     */
    private static function bestMissing(array $endpoints, array $parameters): array
    {
        $variants = array_intersect($parameters, self::TOKEN_PARAMETERS) === []
            ? array_map(fn (string $token): array => [...$parameters, $token], self::TOKEN_PARAMETERS)
            : [$parameters];
        $best = null;

        foreach ($variants as $variant) {
            foreach ($endpoints as $endpoint) {
                $missing = array_values(array_diff($variant, $endpoint['supported_parameters']));

                if ($best === null || count($missing) < count($best)) {
                    $best = $missing;
                }
            }
        }

        return $best ?? $parameters;
    }

    /**
     * @return array{required: list<string>, optional: list<string>, max_tokens: int, reasoning_effort: ?string, max_price: array<string, string>}
     */
    public static function roleConfig(AiRole $role): array
    {
        $config = config("ai.roles.{$role->value}");

        if (! is_array($config)) {
            throw new InvalidArgumentException("No config for AI role [{$role->value}].");
        }

        $required = array_values(array_map('strval', (array) ($config['required'] ?? [])));
        $optional = array_values(array_map('strval', (array) ($config['optional'] ?? [])));
        $sampling = array_intersect([...$required, ...$optional], self::FORBIDDEN);

        if ($sampling !== []) {
            throw new InvalidArgumentException("AI role [{$role->value}] must not send sampling parameters: ".implode(', ', $sampling).'.');
        }

        return [
            'required' => $required,
            'optional' => $optional,
            'max_tokens' => (int) ($config['max_tokens'] ?? 1024),
            'reasoning_effort' => isset($config['reasoning_effort']) ? (string) $config['reasoning_effort'] : null,
            'max_price' => array_map('strval', (array) ($config['max_price'] ?? [])),
        ];
    }
}
