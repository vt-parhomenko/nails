// Оточення E2E (Playwright). Без @types/node: змінні читаються через globalThis.
//
//   E2E_BASE_URL     — адреса стенда (dev — http://localhost:8080, staging — https://<хост staging>);
//   E2E_SLUG         — соло-тенант, на сторінку якого записуємося (dev і staging — демо-тенант з `ops demo:seed`, slug demo);
//   E2E_STUDIO_SLUG  — демо-студія з `ops demo:seed --studio` (slug demo-studio, задача 1.3.2).
const env = (globalThis as unknown as { process?: { env?: Record<string, string | undefined> } }).process?.env ?? {};

export const e2eEnv = {
    baseUrl: env.E2E_BASE_URL ?? 'http://localhost:8080',
    slug: env.E2E_SLUG ?? 'demo',
    studioSlug: env.E2E_STUDIO_SLUG ?? 'demo-studio',
    ci: env.CI !== undefined && env.CI !== '',
};

/**
 * Дані демо-студії (App\Modules\Ops\Support\DemoStudio): змінюються разом.
 */
export const demoStudio = {
    owner: 'Олена',
    master: 'Марія',
    manicure: 'Манікюр із покриттям гель-лаком',
    combo: 'Манікюр + педикюр',
    french: 'Френч',
    removal: 'Зняття покриття',
    instagram: 'demo.studio',
    /** Клієнт у чорному списку студії (DemoStudio::BLOCKED_CLIENT_PHONE). */
    blockedPhone: '0670000099',
};
