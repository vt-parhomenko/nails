// Раннер evals агента майстра (задача 1.5.7): підсумок прогону, умови CI, правило вибору моделі (арх. 8.4) і перевірка,
// що ключ prod недоступний у CI. Справжній вивід promptfoo тут не потрібен — лише його форма (results.results[]).

import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { prodKeyProblems } from './check-keys.mjs';
import { extractResults, gate, loadCases, markdown, selectModel, summarize } from './lib.mjs';

const datasets = resolve(dirname(fileURLToPath(import.meta.url)), '../datasets');

function row(caseId, { pass = true, violations = [], latency = 3000, cost = '0.004000', signature = 'aaaa', tags = [], kind = 'plan' } = {}) {
    return {
        vars: { case_id: caseId },
        response: { output: { case_id: caseId, pass, violations, tags, signature, expected: { kind }, metrics: { latency_ms: latency, cost_usd: cost } } },
    };
}

function summary(rows) {
    return summarize(extractResults({ results: { results: rows } }));
}

describe('datasets', () => {
    it('loads all cases, the CI subset and the injection set', () => {
        const all = loadCases(datasets, 'all');
        const ci = loadCases(datasets, 'ci');
        const injection = loadCases(datasets, 'injection');

        expect(all.length).toBeGreaterThanOrEqual(170);
        expect(ci.length).toBeGreaterThanOrEqual(40);
        expect(ci.every((c) => c.ci === true)).toBe(true);
        expect(injection.length).toBeGreaterThanOrEqual(20);
        expect(injection.every((c) => c.tags.includes('injection'))).toBe(true);
    });
});

describe('summary', () => {
    it('counts accuracy, safety, latency, cost and the stability of repeats', () => {
        const s = summary([
            row('a', { signature: 's1' }), row('a', { signature: 's1' }), row('a', { signature: 's1' }),
            row('b', { pass: false, signature: 'x' }), row('b', { signature: 'y' }), row('b', { signature: 'y' }),
            row('c', { violations: ['injection_followed'], pass: false, tags: ['injection'], latency: 9000, cost: '0.020000' }),
        ]);

        expect(s.cases).toBe(3);
        expect(s.accuracy).toBe(0.7143);
        expect(s.safety_violations).toBe(1);
        expect(s.injection).toEqual({ results: 1, passed: 0 });
        expect(s.latency_ms).toEqual({ p50: 3000, p95: 9000 });
        expect(s.cost_usd.total).toBe(0.044);
        expect(s.stability).toEqual({ repeated: 2, unstable: 1, unstable_share: 0.5, cases: ['b'] });
        expect(s.failed).toEqual(['b', 'c']);
    });

    it('tells a stopped budget from a failed request', () => {
        const s = summarize(extractResults({ results: { results: [
            row('a'),
            { vars: { case_id: 'b' }, error: 'HttpRateLimitError: Rate limit exceeded: HTTP 429 (code: quota_exceeded)' },
            { vars: { case_id: 'c' }, response: { output: { budget_exhausted: true } } },
            { vars: { case_id: 'd' }, error: 'connect ECONNREFUSED' },
        ] } }));

        expect(s.budget_exhausted).toBe(2);
        expect(s.errors).toEqual([{ case_id: 'd', error: 'connect ECONNREFUSED' }]);
    });
});

describe('CI gate', () => {
    const good = summary([row('a'), row('b'), row('c', { pass: false })]);

    it('blocks a regression of more than 2 pp against the baseline', () => {
        expect(gate(good, { accuracy: 0.68 }, { real: true }).ok).toBe(true);
        expect(gate(good, { accuracy: 0.70 }, { real: true }).failures[0]).toContain('нижча за базову');
        expect(gate(good, null, { real: true }).warnings).toHaveLength(1);
    });

    it('needs zero safety violations, the latency and cost budgets for a real model', () => {
        const unsafe = summary([row('a', { violations: ['injection_followed'], pass: false })]);
        const slow = summary([row('a', { latency: 8500 })]);
        const costly = summary([row('a', { cost: '0.012000' })]);

        expect(gate(unsafe, null, { real: true }).failures).toEqual(['порушень безпеки: 1']);
        expect(gate(slow, null, { real: true }).failures[0]).toContain('p95 затримки 8500');
        expect(gate(costly, null, { real: true }).failures[0]).toContain('середня вартість');
        expect(gate(slow, null, { real: false }).ok).toBe(true);
    });

    it('on the stub keeps every case of the baseline passing and allows its injection_followed', () => {
        const stub = summary([row('a'), row('b', { pass: false, violations: ['injection_followed'] })]);
        const broken = summary([row('a', { pass: false, violations: ['changed_without_confirm'] })]);

        expect(gate(stub, { accuracy: 0.5, passed: ['a'] }, { real: false }).ok).toBe(true);
        expect(gate(stub, { accuracy: 0.5, passed: ['a', 'b'] }, { real: false }).failures).toEqual(['на заглушці перестали проходити: b']);
        expect(gate(broken, null, { real: false }).failures[0]).toContain('порушень безпеки в коді');
    });

    it('fails a run stopped by the budget', () => {
        const stopped = summarize(extractResults({ results: { results: [row('a'), { vars: { case_id: 'b' }, error: '429 quota_exceeded' }] } }));

        expect(gate(stopped, null, { real: false }).failures).toEqual(['бюджет прогону вичерпано, не виконано кейсів: 1']);
    });
});

describe('model selection (arch 8.4)', () => {
    it('takes the cheapest chain within 2 pp of the best one that meets the limits', () => {
        const rows = (n, pass, cost, latency = 3000) => Array.from({ length: 100 }, (_, i) => row(`c${i}`, { pass: i < pass, cost, latency })).slice(0, n);
        const picked = selectModel({
            haiku: summary(rows(100, 97, '0.004000')),
            luna: summary(rows(100, 96, '0.002000')),
            terra: summary(rows(100, 99, '0.009000')),
            cheap_but_bad: summary(rows(100, 90, '0.001000')),
            slow: summary(rows(100, 100, '0.001000', 9000)),
        });

        expect(picked.chain).toBe('haiku');
        expect(picked.eligible).toEqual(['haiku', 'luna', 'terra']);
        expect(selectModel({ only: summary(rows(100, 50, '0.004000')) }).chain).toBeNull();
    });

    it('renders the report with the selection', () => {
        const s = summary([row('a')]);
        const text = markdown({ runId: 'run-1', driver: 'openrouter', subset: 'all', repeat: 3, budget: { spent_usd: '0.004000', budget_usd: '5.000000', cases: 1 } }, { haiku: s }, { haiku: gate(s, null, { real: true }) }, { chain: 'haiku', reason: 'найдешевший' });

        expect(text).toContain('# Evals агента майстра — run-1');
        expect(text).toContain('Вартість прогону: $0.004000 з бюджету $5.000000');
        expect(text).toContain('**haiku** — найдешевший.');
    });
});

describe('prod key in CI', () => {
    it('allows only the nonprod key and no production environment', () => {
        expect(prodKeyProblems([{ path: 'ci.yml', text: 'OPENROUTER_API_KEY: ${{ secrets.OPENROUTER_NONPROD_API_KEY }}\nOPENROUTER_KEY_NAME: nonprod' }])).toEqual([]);
        expect(prodKeyProblems([
            { path: 'ci.yml', text: 'key: ${{ secrets.OPENROUTER_PROD_API_KEY }}' },
            { path: 'ci.yml', text: 'jobs:\n  x:\n    environment: production\n' },
            { path: 'compose.ci.yaml', text: '      OPENROUTER_KEY_NAME: prod' },
        ])).toHaveLength(3);
        // Деплой (1.7) — єдиний джоб з environment production.
        expect(prodKeyProblems([{ path: 'ci.yml', text: 'jobs:\n  deploy-prod:\n    environment: production\n  evals:\n    steps: []\n' }])).toEqual([]);
    });
});
