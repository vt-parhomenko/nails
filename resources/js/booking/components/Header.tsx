import { uk } from '../lang/uk';
import { ChevronLeft } from './Icons';

type Props = {
    tenantName: string;
    /** Заголовок; за замовчуванням — «Запис до майстра». */
    title?: string;
    /** Кнопка «Назад» є лише там, куди є повернутися (крок «Контакти»). */
    onBack?: () => void;
};

// Та сама шапка, що й у серверній розмітці (resources/views/public/book.blade.php).
export function Header({ tenantName, title = uk.header.title, onBack }: Props) {
    return (
        <header class={onBack ? 'flex h-15 shrink-0 items-center gap-1 px-3' : 'flex h-15 shrink-0 items-center px-5'}>
            {onBack && (
                <button type="button" aria-label={uk.header.back} onClick={onBack} class="flex size-11 shrink-0 items-center justify-center rounded-xl text-ink">
                    <ChevronLeft class="size-6" />
                </button>
            )}
            <div class="flex min-w-0 flex-col">
                <h1 class="text-lg leading-tight font-bold">{title}</h1>
                <span class="truncate text-xs text-muted">{tenantName}</span>
            </div>
        </header>
    );
}
