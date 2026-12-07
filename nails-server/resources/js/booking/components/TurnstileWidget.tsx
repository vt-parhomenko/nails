import { useEffect, useRef } from 'preact/hooks';
import { loadTurnstile, TURNSTILE_ACTION, type TurnstileApi } from '../turnstile';

type Props = {
    siteKey: string;
    /** Збільшення скидає віджет: токен одноразовий, після відповіді сервера потрібен новий (арх. 7.9). */
    resetKey: number;
    /** Новий токен; null — токена немає (ще не отримано, протух або скинуто). */
    onToken: (token: string | null) => void;
    /** Скрипт Turnstile не завантажився (мережа, блокувальник). */
    onUnavailable: () => void;
};

/** Віджет Cloudflare Turnstile: managed, appearance interaction-only, action booking. Токен оновлює сам, коли той протухає. */
export function TurnstileWidget({ siteKey, resetKey, onToken, onUnavailable }: Props) {
    const containerRef = useRef<HTMLDivElement>(null);
    const widgetRef = useRef<{ api: TurnstileApi; id: string } | null>(null);
    // Колбеки віджета реєструються один раз, тож викликають завжди найсвіжіші обробники.
    const handlersRef = useRef({ onToken, onUnavailable });

    useEffect(() => {
        handlersRef.current = { onToken, onUnavailable };
    });

    useEffect(() => {
        let cancelled = false;

        loadTurnstile().then(
            (api) => {
                if (cancelled || containerRef.current === null) {
                    return;
                }

                const id = api.render(containerRef.current, {
                    sitekey: siteKey,
                    action: TURNSTILE_ACTION,
                    appearance: 'interaction-only',
                    language: 'uk',
                    // Токен живе 300 с: віджет сам бере новий, коли той протухає чи перевірка зависла (арх. 7.9).
                    'refresh-expired': 'auto',
                    'refresh-timeout': 'auto',
                    callback: (token: string) => handlersRef.current.onToken(token),
                    'expired-callback': () => handlersRef.current.onToken(null),
                    'timeout-callback': () => handlersRef.current.onToken(null),
                });

                if (typeof id === 'string') {
                    widgetRef.current = { api, id };
                }
            },
            () => {
                if (!cancelled) {
                    handlersRef.current.onUnavailable();
                }
            },
        );

        return () => {
            cancelled = true;

            if (widgetRef.current !== null) {
                widgetRef.current.api.remove(widgetRef.current.id);
                widgetRef.current = null;
            }
        };
    }, [siteKey]);

    useEffect(() => {
        if (resetKey > 0 && widgetRef.current !== null) {
            widgetRef.current.api.reset(widgetRef.current.id);
        }
    }, [resetKey]);

    return <div ref={containerRef} />;
}
