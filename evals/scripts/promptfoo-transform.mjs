// Відповідь /internal/ai-eval/run → вивід провайдера promptfoo (задача 1.5.7): результат кейсу цілком (для звіту) і
// вартість; 429 ai_eval_budget_exhausted — позначка, що бюджет прогону вичерпано (кейс не виконувався).

export default function transformResponse(json) {
    if (json?.code === 'ai_eval_budget_exhausted') {
        return { output: { budget_exhausted: true, problem: json } };
    }

    if (typeof json?.case_id !== 'string') {
        return { error: `Не результат кейсу: ${JSON.stringify(json).slice(0, 500)}` };
    }

    return { output: json, cost: Number(json.metrics?.cost_usd ?? 0) };
}
