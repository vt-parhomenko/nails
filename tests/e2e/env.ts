// Оточення E2E (Playwright). Без @types/node: змінні читаються через globalThis.
//
//   E2E_BASE_URL — адреса стенда (dev — http://localhost:8080, staging — https://<хост staging>);
//   E2E_SLUG     — тенант, на сторінку якого записуємося (dev і staging — демо-тенант з `ops demo:seed`, slug demo).
const env = (globalThis as unknown as { process?: { env?: Record<string, string | undefined> } }).process?.env ?? {};

export const e2eEnv = {
    baseUrl: env.E2E_BASE_URL ?? 'http://localhost:8080',
    slug: env.E2E_SLUG ?? 'demo',
    ci: env.CI !== undefined && env.CI !== '',
};
