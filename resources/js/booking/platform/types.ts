// Шар Platform (арх. 11.2, TMA-дослідження 10.3; задача 1.3.2): острівець не звертається до середовища напряму —
// кнопки, «Назад», зовнішні посилання, файли й діалоги йдуть через цей інтерфейс. Реалізації:
// - WebPlatform (web.ts) — звичайна сторінка: власні кнопки сторінки, «Назад» через історію браузера;
// - TelegramPlatform (telegram.ts) — Mini App: MainButton, BackButton, haptics, тема Telegram (заготовка, задача 2.4.2).

/** Основна дія кроку (у Telegram — MainButton). */
export type PrimaryAction = {
    label: string;
    enabled: boolean;
    /** Іде відправка: кнопка показує прогрес і не натискається. */
    busy: boolean;
    onClick: () => void;
};

export type HapticKind = 'selection' | 'success' | 'warning' | 'error';

/** Кольори середовища як CSS-змінні (у Telegram — --tg-theme-*, арх. 11.8). */
export type PlatformTheme = Readonly<Record<string, string>>;

/** Файл, який людина зберігає собі (запис у календар .ics). */
export type DownloadableFile = {
    name: string;
    mimeType: string;
    content: string;
};

export interface Platform {
    readonly kind: 'web' | 'telegram';
    /**
     * true — основну дію й «Назад» показує середовище (Telegram MainButton і BackButton): сторінка власних кнопок не
     * малює, а передає їх через setPrimaryAction і setBack. false — сторінка малює свої кнопки, а setPrimaryAction —
     * нічого не робить.
     */
    readonly hasNativeControls: boolean;
    /** Острівець готовий (Telegram: ready() і expand()). */
    ready(): void;
    /** Тема середовища; null — лише CSS-токени сторінки. */
    theme(): PlatformTheme | null;
    onThemeChange(listener: (theme: PlatformTheme) => void): () => void;
    setPrimaryAction(action: PrimaryAction | null): void;
    /** Обробник «Назад» поточного кроку (системна кнопка «Назад» теж веде сюди); null — кроку назад немає. */
    setBack(handler: (() => void) | null): void;
    haptic(kind: HapticKind): void;
    confirm(message: string): Promise<boolean>;
    alert(message: string): Promise<void>;
    /** Телефон зі середовища (Telegram requestContact); null — немає такої можливості чи людина відмовилася. */
    requestPhone(): Promise<string | null>;
    /** Дозвіл писати людині (Telegram requestWriteAccess); у вебі — false. */
    requestNotifications(): Promise<boolean>;
    /**
     * Відкрити стороннє посилання (Instagram, карта, Viber). true — відкрило середовище, тож звичайний перехід за
     * посиланням треба скасувати; false — нехай браузер відкриє його сам (звичайне посилання <a>).
     */
    openExternal(url: string): boolean;
    /** Зберегти файл (у Telegram — downloadFile за адресою сервера, арх. 11.8). */
    downloadFile(file: DownloadableFile): void;
    close(): void;
    /** Питати підтвердження перед закриттям (незбережене введення). */
    enableCloseGuard(enabled: boolean): void;
}
