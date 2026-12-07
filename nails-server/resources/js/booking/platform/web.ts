// WebPlatform (арх. 11.2, задача 1.3.2): звичайна сторінка в браузері. Кнопки малює сама сторінка, «Назад» кроку —
// запис в історії браузера, тож системна кнопка «Назад» повертає на попередній крок, а не зі сторінки.
import type { DownloadableFile, Platform, PlatformTheme } from './types';

/** Позначка запису історії кроку з «Назад». */
export const HISTORY_MARK = 'bookingStep';

/** Те, що WebPlatform бере з window (у тестах — підробка). */
export type BrowserWindow = {
    readonly history: { readonly state: unknown; pushState(data: unknown, unused: string): void; back(): void };
    addEventListener(type: 'popstate' | 'beforeunload', listener: (event: Event) => void): void;
    removeEventListener(type: 'popstate' | 'beforeunload', listener: (event: Event) => void): void;
    confirm(message: string): boolean;
    alert(message: string): void;
};

export class WebPlatform implements Platform {
    readonly kind = 'web';

    readonly hasNativeControls = false;

    private backHandler: (() => void) | null = null;

    /** Ми додали запис історії для поточного кроку й він ще не знятий. */
    private pushed = false;

    private readonly onPopState = (): void => {
        if (!this.pushed) {
            return;
        }

        // Системна «Назад» уже зняла наш запис історії.
        this.pushed = false;
        this.backHandler?.();
    };

    private readonly onBeforeUnload = (event: Event): void => {
        event.preventDefault();
    };

    constructor(private readonly win: BrowserWindow) {
        win.addEventListener('popstate', this.onPopState);
    }

    ready(): void {}

    theme(): PlatformTheme | null {
        return null;
    }

    onThemeChange(): () => void {
        return () => {};
    }

    setPrimaryAction(): void {}

    setBack(handler: (() => void) | null): void {
        this.backHandler = handler;

        if (handler !== null && !this.pushed) {
            this.win.history.pushState({ [HISTORY_MARK]: true }, '');
            this.pushed = true;
        } else if (handler === null && this.pushed) {
            // Крок закрито кнопкою сторінки: знімаємо свій запис, щоб системна «Назад» не повторила перехід.
            this.pushed = false;

            if (isMarked(this.win.history.state)) {
                this.win.history.back();
            }
        }
    }

    haptic(): void {}

    confirm(message: string): Promise<boolean> {
        return Promise.resolve(this.win.confirm(message));
    }

    alert(message: string): Promise<void> {
        this.win.alert(message);

        return Promise.resolve();
    }

    requestPhone(): Promise<string | null> {
        return Promise.resolve(null);
    }

    requestNotifications(): Promise<boolean> {
        return Promise.resolve(false);
    }

    openExternal(): boolean {
        return false;
    }

    downloadFile(file: DownloadableFile): void {
        const url = URL.createObjectURL(new Blob([file.content], { type: file.mimeType }));
        const link = document.createElement('a');
        link.href = url;
        link.download = file.name;
        document.body.appendChild(link);
        link.click();
        link.remove();
        // Посилання на Blob живе, доки браузер не забере файл.
        setTimeout(() => URL.revokeObjectURL(url), 60_000);
    }

    close(): void {}

    enableCloseGuard(enabled: boolean): void {
        this.win.removeEventListener('beforeunload', this.onBeforeUnload);

        if (enabled) {
            this.win.addEventListener('beforeunload', this.onBeforeUnload);
        }
    }
}

function isMarked(state: unknown): boolean {
    return typeof state === 'object' && state !== null && HISTORY_MARK in state;
}
