// Кейси датасетів evals/datasets як тести promptfoo (задача 1.5.7): кейс цілком іде на сервер рядком case_json,
// EVAL_SUBSET — ci (позначені ci: true), all або injection.

import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadCases } from './lib.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../datasets');

export default async function generateTests() {
    return loadCases(root, process.env.EVAL_SUBSET ?? 'all').map((row) => ({
        description: `${row.id}: ${row.input}`,
        vars: { case_id: row.id, case_json: JSON.stringify(row) },
        metadata: { tags: row.tags },
    }));
}
