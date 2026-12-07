#!/usr/bin/env node
// Ключ prod недоступний у CI й середовищі eval (арх. 8.2, 8.10; задача 1.5.7): CI-джоби й оточення CI бачать лише ключ
// nonprod. Перевіряє файли репозиторію (CI запускає це перед evals):
// - workflow GitHub Actions посилаються лише на секрет OPENROUTER_NONPROD_API_KEY, а не на інші секрети OpenRouter;
// - GitHub environment production (там ключ prod) бере лише джоб деплою (id deploy*, задача 1.7);
// - у deploy/compose.ci.yaml OPENROUTER_KEY_NAME — лише nonprod.
//
//   node evals/scripts/check-keys.mjs [корінь репозиторію]

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

export const ALLOWED_SECRETS = ['OPENROUTER_NONPROD_API_KEY'];

/**
 * Джоб workflow, до якого належить кожен рядок (за відступом «  <id>:» під jobs:); деплой (deploy*) — єдиний, кому
 * дозволено environment production і ключ prod.
 *
 * @param {string} text
 * @returns {Array<{job: string|null, line: string}>}
 */
function linesByJob(text) {
    let inJobs = false;
    let job = null;

    return text.split('\n').map((line) => {
        if (/^jobs:\s*$/.test(line)) {
            inJobs = true;
        } else if (/^\S/.test(line)) {
            inJobs = false;
            job = null;
        } else if (inJobs && /^ {2}([A-Za-z0-9_-]+):\s*$/.test(line)) {
            job = line.trim().slice(0, -1);
        }

        return { job, line };
    });
}

/**
 * @param {Array<{path: string, text: string}>} files
 * @returns {string[]} проблеми (порожньо — усе гаразд)
 */
export function prodKeyProblems(files) {
    const problems = [];

    for (const { path, text } of files) {
        for (const { job, line } of linesByJob(text)) {
            const deploy = job !== null && job.startsWith('deploy');

            for (const match of line.matchAll(/secrets\.([A-Z0-9_]*OPENROUTER[A-Z0-9_]*)/g)) {
                if (!deploy && !ALLOWED_SECRETS.includes(match[1])) {
                    problems.push(`${path}: секрет ${match[1]} — у CI дозволено лише ${ALLOWED_SECRETS.join(', ')}`);
                }
            }

            if (!deploy && /^\s*environment:\s*(?:name:\s*)?['"]?production['"]?\s*$/.test(line)) {
                problems.push(`${path}: environment production (ключ prod) поза джобом деплою${job ? ` (${job})` : ''}`);
            }

            for (const match of line.matchAll(/OPENROUTER_KEY_NAME:\s*['"]?([a-z_-]+)['"]?/g)) {
                if (match[1] !== 'nonprod') {
                    problems.push(`${path}: OPENROUTER_KEY_NAME ${match[1]} — у CI лише nonprod`);
                }
            }
        }
    }

    return problems;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const root = resolve(process.argv[2] ?? resolve(fileURLToPath(import.meta.url), '../../..'));
    const workflows = resolve(root, '.github/workflows');
    const paths = [
        ...(existsSync(workflows) ? readdirSync(workflows).filter((f) => /\.ya?ml$/.test(f)).map((f) => resolve(workflows, f)) : []),
        resolve(root, 'deploy/compose.ci.yaml'),
    ];
    const problems = prodKeyProblems(paths.map((path) => ({ path: path.slice(root.length + 1), text: readFileSync(path, 'utf8') })));

    if (problems.length > 0) {
        console.error(['Ключ prod доступний у CI:', ...problems].join('\n- '));
        process.exit(1);
    }

    console.log(`Ключ prod у CI недоступний (${paths.length} файлів перевірено).`);
}
