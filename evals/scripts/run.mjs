#!/usr/bin/env node
// Раннер evals агента майстра (арх. 8.10; задача 1.5.7): preflight середовища eval → promptfoo по кожному ланцюжку моделей
// матриці (спільний run_id — спільний бюджет із жорсткою зупинкою) → звіт (report.json, report.md) → умови CI.
//
//   node scripts/run.mjs --subset=ci --budget=ci --baseline=baselines/ci.json --gate          # CI-підмножина (~50)
//   node scripts/run.mjs --subset=all --repeat=3 --budget=nightly \
//     --matrix="anthropic/claude-haiku-5.5;openai/gpt-6-luna;openai/gpt-6.1-terra"           # нічний прогін і вибір моделі
//   node scripts/run.mjs --subset=ci --baseline=baselines/ci.json --update-baseline           # записати базову точність
//
// Оточення: AI_EVAL_URL (адреса застосунку в APP_ENV=eval), AI_EVAL_TOKEN. Код виходу: 0 — умови виконано (або --gate
// не задано), 1 — умови CI не виконано, 2 — середовище не готове (preflight).

import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { extractResults, gate, markdown, selectModel, summarize } from './lib.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const args = Object.fromEntries(process.argv.slice(2).map((arg) => {
    const [key, ...value] = arg.replace(/^--/, '').split('=');

    return [key, value.length === 0 ? true : value.join('=')];
}));

const url = (process.env.AI_EVAL_URL ?? 'http://localhost:8080').replace(/\/$/, '');
const token = process.env.AI_EVAL_TOKEN ?? '';
const subset = String(args.subset ?? 'all');
const repeat = Math.max(1, Number(args.repeat ?? 1));
const budget = String(args.budget ?? 'nightly');
const concurrency = Math.max(1, Number(args.concurrency ?? 4));
const runId = String(args['run-id'] ?? `run-${new Date().toISOString().replace(/[-:]/g, '').slice(0, 15)}-${randomBytes(3).toString('hex')}`);
const out = resolve(root, String(args.out ?? `reports/${runId}`));

async function preflight() {
    try {
        const response = await fetch(`${url}/internal/ai-eval/preflight`, { headers: { Accept: 'application/json', 'X-Eval-Token': token } });

        if (!response.ok) {
            return { error: `preflight ${response.status}: ${(await response.text()).slice(0, 300)}` };
        }

        return await response.json();
    } catch (error) {
        return { error: `preflight: ${error.message}` };
    }
}

const ready = await preflight();

if (ready.error || ready.violation) {
    console.error(`Середовище eval не готове: ${ready.error ?? `ключ не nonprod (${ready.violation})`}`);
    process.exit(2);
}

const driver = ready.driver === 'stub' ? 'stub' : 'openrouter';
const chains = args.matrix ? String(args.matrix).split(';').map((c) => c.trim()).filter(Boolean) : [''];
mkdirSync(out, { recursive: true });
console.log(`Прогін ${runId}: драйвер ${driver}, набір ${subset}, повторів ${repeat}, бюджет ${budget}, ланцюжків ${chains.length}.`);

const summaries = {};
const gates = {};
const baselinePath = args.baseline ? resolve(root, String(args.baseline)) : null;
const baselines = baselinePath && existsSync(baselinePath) ? JSON.parse(readFileSync(baselinePath, 'utf8')) : {};

for (const [i, chain] of chains.entries()) {
    const label = driver === 'stub' ? 'stub' : (chain || ready.models.join(','));
    const file = resolve(out, `promptfoo-${i + 1}.json`);
    const promptfoo = resolve(root, 'node_modules/.bin/promptfoo');
    const result = spawnSync(promptfoo, [
        'eval', '-c', resolve(root, 'promptfooconfig.yaml'), '--no-cache', '--no-write', '--no-progress-bar', '--no-table',
        '--repeat', String(repeat), '--max-concurrency', String(concurrency), '--output', file,
    ], {
        cwd: root,
        stdio: 'inherit',
        env: {
            ...process.env,
            AI_EVAL_URL: url, AI_EVAL_TOKEN: token, AI_EVAL_RUN_ID: runId, AI_EVAL_BUDGET: budget, AI_EVAL_MODELS: chain, EVAL_SUBSET: subset,
            PROMPTFOO_DISABLE_TELEMETRY: '1', PROMPTFOO_DISABLE_UPDATE: '1', PROMPTFOO_DISABLE_SHARING: '1',
            PROMPTFOO_CONFIG_DIR: resolve(out, '.promptfoo'),
        },
    });

    // 100 — у прогоні є невдалі кейси (умови рахує звіт нижче); інше ненульове — збій самого promptfoo.
    if (![0, 100].includes(result.status ?? 1) || !existsSync(file)) {
        console.error(`promptfoo завершився з кодом ${result.status} для ланцюжка «${label}».`);
        process.exit(1);
    }

    const summary = summarize(extractResults(JSON.parse(readFileSync(file, 'utf8'))));
    summaries[label] = summary;
    gates[label] = gate(summary, baselines[label], { real: driver !== 'stub' });

    if (args['update-baseline'] && baselinePath) {
        baselines[label] = { accuracy: summary.accuracy, cases: summary.cases, recorded_at: new Date().toISOString().slice(0, 10), run_id: runId, passed: summary.passed_cases };
    }
}

const selection = chains.length > 1 ? selectModel(summaries) : null;
const spent = Object.values(summaries).reduce((sum, s) => sum + (s.cost_usd.total ?? 0), 0);
const meta = { runId, driver, subset, repeat, budget: { spent_usd: spent.toFixed(6), budget_usd: ready.budgets?.[budget] ?? '?', cases: Object.values(summaries).reduce((n, s) => n + s.scored, 0) } };
const report = { ...meta, rules: 'арх. 8.4, 8.10', summaries, gates, selection, preflight: { models: ready.models, budgets: ready.budgets } };

writeFileSync(resolve(out, 'report.json'), `${JSON.stringify(report, null, 2)}\n`);
writeFileSync(resolve(out, 'report.md'), markdown(meta, summaries, gates, selection));

if (args['update-baseline'] && baselinePath) {
    // Копія — і в звіт: у CI каталог evals тимчасовий, базу комітять з артефакту.
    writeFileSync(baselinePath, `${JSON.stringify(baselines, null, 4)}\n`);
    writeFileSync(resolve(out, 'baseline.json'), `${JSON.stringify(baselines, null, 4)}\n`);
    console.log(`Базову точність записано: ${baselinePath} (копія — ${out}/baseline.json)`);
}

console.log(readFileSync(resolve(out, 'report.md'), 'utf8'));
console.log(`Звіт: ${out}/report.md, report.json; вивід promptfoo: ${out}/promptfoo-*.json`);

process.exit(args.gate && Object.values(gates).some((g) => !g.ok) ? 1 : 0);
