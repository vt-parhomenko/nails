// Вибір реалізації Platform (арх. 11.2). Поки є лише веб; режим Telegram (/{slug}/tg, TelegramPlatform) підключить
// задача 2.4.2.
import { WebPlatform } from './web';
import type { Platform } from './types';

export type { DownloadableFile, Platform, PrimaryAction } from './types';

export function createPlatform(win: Window): Platform {
    return new WebPlatform(win);
}
