<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Contracts\AgentGateway;
use App\Modules\Ai\Contracts\SttGateway;
use App\Modules\Ai\Data\AgentRequest;
use App\Modules\Ai\Data\SttRequest;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Exceptions\AiUnavailable;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use App\Modules\Ai\Exceptions\SttFailed;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ai:smoke — справжній виклик через шлюз для перевірки на staging чи з ключем bench (задача 1.5.2, спайк 1.1.S2):
 * один хід ролі без інструментів (і STT, якщо дано --audio) для тенанта за slug — факт із фактичною вартістю пишеться в
 * usage_events, як у роботі. --probe — окремий сирий запит до OpenRouter з навмисно непідтримуваним параметром
 * (temperature для ланцюжка ролі з require_parameters: true): що OpenRouter відповідає, коли ендпоінтів не лишилося.
 * Витрачає кредити тенанта (крім --probe, який іде повз облік і коштує ≤ одного кроку max_tokens 16).
 */
final class SmokeCommand extends Command
{
    protected $signature = 'ai:smoke
        {slug : Тенант (демо-кабінет staging)}
        {--role=master_agent : Роль: master_agent, master_agent_escalation, client_agent, guard_s1, guard_s2}
        {--prompt=Скажи одним словом: працює? : Репліка користувача}
        {--audio= : Файл M4A для STT (до 60 с і 2 MB)}
        {--duration=5000 : Тривалість аудіо в мс для оцінки вартості}
        {--probe : Сирий запит з temperature і require_parameters (поведінка «немає ендпоінтів»)}';

    protected $description = 'Make one real call through the OpenRouter gateway and print what was recorded';

    public function handle(TenantSlugResolver $slugs, AgentGateway $agents, SttGateway $stt, HttpFactory $http): int
    {
        $tenant = $slugs->resolve((string) $this->argument('slug'))?->tenantId;
        $role = AiRole::tryFrom((string) $this->option('role'));

        if ($tenant === null || $role === null) {
            $this->error('Unknown tenant slug or role.');

            return self::FAILURE;
        }

        if ($this->option('probe')) {
            return $this->probe($http, $role);
        }

        try {
            $result = $agents->run(new AgentRequest($tenant, $role, 'Відповідай українською, одним реченням.', (string) $this->option('prompt'), turnId: (string) Str::uuid7()));
            $this->line("Agent: {$result->text} (stop: {$result->stopReason->value}, cost: {$result->costMicros} µ$)");

            foreach ($result->steps as $step) {
                $this->line("  step {$step->seq}: {$step->model} via {$step->provider}, {$step->generationId}, {$step->promptTokens}/{$step->completionTokens} tokens, {$step->costMicros} µ$ {$step->costStatus->value}, {$step->latencyMs} ms, usage_event {$step->usageEventId}");
            }

            $audio = $this->option('audio');

            if (is_string($audio) && $audio !== '') {
                $bytes = is_file($audio) ? (string) file_get_contents($audio) : throw new RuntimeException("No file {$audio}.");
                $transcript = $stt->transcribe(new SttRequest($tenant, $bytes, 'audio/mp4', (int) $this->option('duration')));
                $this->line("STT: {$transcript->text}");
                $this->line("  {$transcript->model}, {$transcript->generationId}, {$transcript->audioSeconds} s, {$transcript->costMicros} µ$, {$transcript->latencyMs} ms, words: ".count($transcript->words).', fallback: '.($transcript->fallbackUsed ? 'yes' : 'no'));
            }
        } catch (AiUnavailable|ModelChainUnavailable|SttFailed|InsufficientCredits|DailyAiLimitExceeded|UsageCostUnknown $e) {
            $this->error($e::class.': '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function probe(HttpFactory $http, AiRole $role): int
    {
        $response = $http->baseUrl(config()->string('ai.openrouter.base_url'))
            ->withToken((string) config('ai.providers.openrouter.key'))
            ->acceptJson()
            ->timeout(30)
            ->post('/chat/completions', [
                'models' => (array) config("ai.roles.{$role->value}.models"),
                'messages' => [['role' => 'user', 'content' => 'Скажи «так».']],
                'max_tokens' => 16,
                'temperature' => 0,
                'provider' => ['zdr' => true, 'data_collection' => 'deny', 'require_parameters' => true],
            ]);

        $this->line("HTTP {$response->status()}");
        $this->line((string) json_encode($response->json(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
