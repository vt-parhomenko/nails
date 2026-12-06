// Cloudflare Turnstile (арх. 7.9, 11.2): скрипт вантажимо лише на кроці «Контакти», віджет — managed з
// appearance: interaction-only (більшість людей його не побачить) і action: booking, як перевіряє сервер.

export type TurnstileApi = {
    render(container: HTMLElement, options: Record<string, unknown>): string | null | undefined;
    reset(widgetId: string): void;
    remove(widgetId: string): void;
};

declare global {
    interface Window {
        turnstile?: TurnstileApi;
    }
}

const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

/** Дія віджета — та сама, що перевіряє сервер (PublicBookingController::TURNSTILE_ACTION). */
export const TURNSTILE_ACTION = 'booking';

let loading: Promise<TurnstileApi> | null = null;

/** Завантажує скрипт один раз на сторінку; невдача дозволяє спробувати знову. */
export function loadTurnstile(): Promise<TurnstileApi> {
    if (window.turnstile) {
        return Promise.resolve(window.turnstile);
    }

    loading ??= new Promise<TurnstileApi>((resolve, reject) => {
        const script = document.createElement('script');
        script.src = SCRIPT_URL;
        script.async = true;
        script.onload = () => (window.turnstile ? resolve(window.turnstile) : reject(new Error('Turnstile API is missing')));
        script.onerror = () => {
            loading = null;
            script.remove();
            reject(new Error('Turnstile script failed to load'));
        };
        document.head.appendChild(script);
    });

    return loading;
}
