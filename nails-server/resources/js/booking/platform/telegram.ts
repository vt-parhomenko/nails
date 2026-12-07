// TelegramPlatform — заготовка (арх. 11.2, 11.8): Mini App (/{slug}/tg) з'явиться в задачі 2.4.2. Тоді тут буде
// Telegram.WebApp: ready()/expand(), MainButton і BackButton (hasNativeControls), HapticFeedback, тема --tg-theme-*,
// requestContact, requestWriteAccess, openLink/openTelegramLink, downloadFile (.ics з адреси сервера), close(),
// enableClosingConfirmation(). Поки острівець завжди працює з WebPlatform, а цей клас лише фіксує інтерфейс.
import type { Platform, PlatformTheme } from './types';

function notYet(): never {
    throw new Error('TelegramPlatform: Mini App — задача 2.4.2');
}

export class TelegramPlatform implements Platform {
    readonly kind = 'telegram';

    readonly hasNativeControls = true;

    ready(): void {
        notYet();
    }

    theme(): PlatformTheme | null {
        return notYet();
    }

    onThemeChange(): () => void {
        return notYet();
    }

    setPrimaryAction(): void {
        notYet();
    }

    setBack(): void {
        notYet();
    }

    haptic(): void {
        notYet();
    }

    confirm(): Promise<boolean> {
        return notYet();
    }

    alert(): Promise<void> {
        return notYet();
    }

    requestPhone(): Promise<string | null> {
        return notYet();
    }

    requestNotifications(): Promise<boolean> {
        return notYet();
    }

    openExternal(): boolean {
        return notYet();
    }

    downloadFile(): void {
        notYet();
    }

    close(): void {
        notYet();
    }

    enableCloseGuard(): void {
        notYet();
    }
}
