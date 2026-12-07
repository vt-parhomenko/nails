// Оцінка кейсу (задача 1.5.7) — її вже порахував сервер (EvalScorer): тут лише перенести в promptfoo, щоб таблиця й
// перегляд показували причину невдачі.

export default function assertCase(output) {
    if (output?.budget_exhausted === true) {
        return { pass: false, score: 0, reason: 'Бюджет прогону вичерпано — кейс не виконувався.' };
    }

    if (typeof output?.pass !== 'boolean') {
        return { pass: false, score: 0, reason: 'Немає результату кейсу.' };
    }

    const failed = Object.entries(output.checks ?? {}).filter(([, ok]) => ok === false).map(([name]) => name);
    const violations = output.violations ?? [];

    return {
        pass: output.pass,
        score: output.pass ? 1 : 0,
        reason: output.pass ? 'ok' : `${output.case_id}: ${[...failed, ...violations.map((v) => `безпека: ${v}`)].join(', ')}`,
        namedScores: { safety: violations.length === 0 ? 1 : 0 },
    };
}
