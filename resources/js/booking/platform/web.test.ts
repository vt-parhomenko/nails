import { describe, expect, it, vi } from 'vitest';
import type { Platform } from './types';
import { HISTORY_MARK, WebPlatform, type BrowserWindow } from './web';

/** Підробка window з історією: pushState додає запис, back() знімає його й шле popstate. */
function fakeWindow() {
    const entries: unknown[] = [null];
    const listeners = new Map<string, Set<(event: Event) => void>>();
    const fire = (type: string) => listeners.get(type)?.forEach((listener) => listener(new Event(type)));
    const win: BrowserWindow & { systemBack(): void; entries: unknown[] } = {
        entries,
        history: {
            get state() {
                return entries[entries.length - 1];
            },
            pushState: (data: unknown) => {
                entries.push(data);
            },
            back: () => {
                entries.pop();
                fire('popstate');
            },
        },
        addEventListener: (type, listener) => {
            listeners.set(type, (listeners.get(type) ?? new Set()).add(listener));
        },
        removeEventListener: (type, listener) => {
            listeners.get(type)?.delete(listener);
        },
        confirm: () => true,
        alert: () => {},
        systemBack: () => win.history.back(),
    };

    return win;
}

describe('WebPlatform', () => {
    it('turns the system Back button into the step back handler', () => {
        const win = fakeWindow();
        const platform = new WebPlatform(win);
        const back = vi.fn();

        platform.setBack(back);
        expect(win.entries).toEqual([null, { [HISTORY_MARK]: true }]);

        win.systemBack();
        expect(back).toHaveBeenCalledTimes(1);

        // Крок уже закрито системною «Назад»: знімати нічого.
        platform.setBack(null);
        expect(win.entries).toEqual([null]);
    });

    it('drops its history entry when the page closes the step itself', () => {
        const win = fakeWindow();
        const platform = new WebPlatform(win);
        const back = vi.fn();

        platform.setBack(back);
        platform.setBack(back);
        expect(win.entries).toHaveLength(2);

        platform.setBack(null);
        expect(win.entries).toEqual([null]);
        expect(back).not.toHaveBeenCalled();
    });

    it('draws its own buttons and lets the browser open external links', () => {
        const platform: Platform = new WebPlatform(fakeWindow());

        expect(platform.hasNativeControls).toBe(false);
        expect(platform.openExternal('https://instagram.com/demo')).toBe(false);
        expect(platform.theme()).toBeNull();
    });
});
