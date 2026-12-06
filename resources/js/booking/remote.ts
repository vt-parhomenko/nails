// Завантаження живих даних (вільні дні, вікна дня) з кешем на час перебування на сторінці.
import { useEffect, useState } from 'preact/hooks';

export type Remote<T> = { status: 'idle' } | { status: 'loading' } | { status: 'ready'; data: T } | { status: 'error' };

export type RemoteHandle<T> = {
    remote: Remote<T>;
    /** Повторити невдале завантаження. */
    retry: () => void;
    /** Забути все завантажене (після 409: вікна змінилися) і завантажити поточне заново. */
    invalidate: () => void;
};

/**
 * Дані за ключем: null — нічого не вантажити. Попередній запит скасовується, коли ключ змінюється, тож відповідь
 * на старий ключ (інший місяць, інша послуга) не перезапише новий. `load` має залежати лише від того, що вже
 * закодовано в ключі.
 */
export function useRemote<T>(key: string | null, load: (signal: AbortSignal) => Promise<T>): RemoteHandle<T> {
    const [cache, setCache] = useState<Record<string, T>>({});
    const [failedKey, setFailedKey] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);
    const cached = key === null ? undefined : cache[key];
    const missing = key !== null && cached === undefined;

    useEffect(() => {
        if (key === null || !missing) {
            return;
        }

        const controller = new AbortController();

        load(controller.signal).then(
            (data) => {
                if (!controller.signal.aborted) {
                    setCache((current) => ({ ...current, [key]: data }));
                }
            },
            () => {
                if (!controller.signal.aborted) {
                    setFailedKey(key);
                }
            },
        );

        return () => controller.abort();
        // load залежить лише від ключа (див. вище), тож ключа й лічильника спроб достатньо.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, missing, attempt]);

    let remote: Remote<T>;

    if (key === null) {
        remote = { status: 'idle' };
    } else if (cached !== undefined) {
        remote = { status: 'ready', data: cached };
    } else if (failedKey === key) {
        remote = { status: 'error' };
    } else {
        remote = { status: 'loading' };
    }

    return {
        remote,
        retry: () => {
            setFailedKey(null);
            setAttempt((n) => n + 1);
        },
        invalidate: () => {
            setCache({});
            setFailedKey(null);
            setAttempt((n) => n + 1);
        },
    };
}
