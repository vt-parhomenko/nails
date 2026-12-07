<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Actions\StoreAiPayload;
use App\Modules\Ai\Contracts\AgentGateway;
use App\Modules\Ai\Contracts\AgentTool;
use App\Modules\Ai\Data\AgentMessage;
use App\Modules\Ai\Data\AgentRequest;
use App\Modules\Ai\Data\AgentResult;
use App\Modules\Ai\Enums\StopReason;
use App\Modules\Ai\Support\Middleware\BudgetMiddleware;
use App\Modules\Ai\Support\Middleware\MeteredStep;
use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Contracts\CostMeter;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

/**
 * AgentGateway на laravel/ai 1.5.0 (арх. 8.0 п. 4, 8.2): ланцюжок моделей ролі (config + ai_settings.model_overrides),
 * параметри з каталогу (RequestParams, require_parameters: true), ZDR і data_collection: deny у кожному запиті,
 * user — HMAC тенанта, session_id — хід. Кроки йдуть через BudgetMiddleware (бюджет і межа часу ходу) і MeteredStep
 * (CostMeter, повтор, ai_payloads). Драйвер — OpenRouter або заглушка (AiDriver).
 */
final readonly class OpenRouterAgentGateway implements AgentGateway
{
    public function __construct(
        private RequestParams $params,
        private ModelChains $chains,
        private CostMeter $meter,
        private CostEstimator $estimator,
        private TenantDb $tenantDb,
        private StoreAiPayload $storePayload,
        private Dispatcher $bus,
        private ProviderErrors $errors,
    ) {}

    public function run(AgentRequest $request): AgentResult
    {
        $driver = AiDriver::current();
        $models = $this->chains->forTenant($request->tenantId, $request->role);
        $plan = $this->params->plan($request->role, $models);
        $config = (array) config("ai.roles.{$request->role->value}");
        $body = $plan->body(TenantHash::of($request->tenantId), $request->turnId);
        $maxSteps = max(1, (int) ($config['max_steps'] ?? 8));

        $run = new AgentRun(
            tenantId: $request->tenantId,
            role: $request->role,
            usageProvider: $driver,
            models: $models,
            body: $body,
            maxTokens: $plan->maxTokens,
            budgetMicros: min($this->meter->runBudget($request->tenantId, $request->role->runBudget()), $request->budgetMicros ?? PHP_INT_MAX),
            timeoutSeconds: min((int) ($config['run_timeout'] ?? 45), $request->timeoutSeconds ?? PHP_INT_MAX),
            turnId: $request->turnId,
            toolBytes: self::toolBytes($request->tools),
            cancelled: $request->cancelled,
            escalate: $request->escalate,
        );
        $middleware = [
            new BudgetMiddleware($run, $this->estimator),
            new MeteredStep($run, $this->meter, $this->estimator, $this->tenantDb, $this->storePayload, $this->bus),
        ];
        $tools = array_map(fn (AgentTool $tool): ToolAdapter => new ToolAdapter($tool), $request->tools);
        // max_tokens надсилає SDK (maxTokens()), max_completion_tokens — тіло плану.
        $maxTokens = $plan->tokenParameter === 'max_tokens' ? $plan->maxTokens : null;

        $agent = $request->schema === null
            ? new GatewayAgent($request->instructions, $tools, $middleware, $body, $maxTokens, $maxSteps)
            : new StructuredGatewayAgent($request->instructions, $tools, $middleware, $body, $maxTokens, $maxSteps, $request->schema);

        $agent->withMessages(array_map(
            fn (AgentMessage $message): array => ['role' => $message->role, 'content' => $message->content],
            $request->history,
        ));

        try {
            $response = $agent->prompt($request->prompt, provider: $driver, model: $models[0], timeout: (int) ($config['step_timeout'] ?? 25));
        } catch (Throwable $e) {
            throw $this->errors->translate($e) ?? $e;
        }

        $steps = $run->steps();

        return new AgentResult(
            role: $request->role,
            text: $response->text,
            structured: $response instanceof StructuredAgentResponse ? $response->structured : null,
            steps: $steps,
            stopReason: $run->stopReason() ?? self::stopReason($response, count($steps), $maxSteps),
            costMicros: $run->spentMicros(),
            models: $models,
        );
    }

    private static function stopReason(AgentResponse $response, int $steps, int $maxSteps): StopReason
    {
        $last = $response->steps->last();

        return $steps >= $maxSteps && $last !== null && $last->toolCalls !== [] ? StopReason::MaxSteps : StopReason::Completed;
    }

    /**
     * Розмір визначень інструментів у запиті (для оцінки вхідних токенів кроку).
     *
     * @param  list<AgentTool>  $tools
     */
    private static function toolBytes(array $tools): int
    {
        $bytes = 0;

        foreach ($tools as $tool) {
            $schema = $tool->schema(new JsonSchemaTypeFactory);
            $bytes += strlen($tool->name()) + strlen($tool->description()) + 64
                + ($schema === [] ? 0 : strlen(PromptSize::json((new ObjectSchema($schema))->toSchema())));
        }

        return $bytes;
    }
}
