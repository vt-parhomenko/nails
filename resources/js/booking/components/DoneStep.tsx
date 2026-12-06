import type { Booking } from '../api';
import { dateOfMoment } from '../dates';
import { formatDayLabel, formatMoney, formatTimeRange } from '../format';
import { uk } from '../lang/uk';
import { formatPhoneDigits } from '../validation';
import { Check } from './Icons';

type Props = {
    booking: Booking;
    name: string;
    /** 9 цифр після +380. */
    phone: string;
    showStaff: boolean;
};

/**
 * Крок 3 «Готово» (арх. 11.4). «Змінити час» і «Скасувати запис» ведуть на /b/{code} (manage_url); сторінка
 * керування записом з'явиться в задачі 1.3.3. «Додати в календар» (.ics) і кнопка Telegram — 1.3.2 і етап 2.
 */
export function DoneStep({ booking, name, phone, showStaff }: Props) {
    const rows: Array<[string, string]> = [
        [uk.done.service, booking.service.name],
        ...(showStaff ? ([[uk.done.staff, booking.staff.display_name]] as Array<[string, string]>) : []),
        [uk.done.date, formatDayLabel(dateOfMoment(booking.starts_at))],
        [uk.done.time, formatTimeRange(booking.starts_at, booking.ends_at)],
        [uk.done.price, formatMoney(booking.total_price_amount, booking.currency)],
    ];

    return (
        <main class="flex flex-1 flex-col items-center justify-center gap-5 px-7 pt-2 pb-10 text-center">
            <div class="flex size-21 items-center justify-center rounded-full bg-accent-soft text-accent">
                <Check class="size-10" />
            </div>
            <h2 class="text-2xl font-extrabold">{booking.status === 'confirmed' ? uk.done.confirmed : uk.done.pending}</h2>

            <dl class="flex w-full flex-col gap-3 rounded-2xl border border-line bg-surface p-5 text-left text-sm">
                {rows.map(([label, value]) => (
                    <Row key={label} label={label} value={value} />
                ))}
                <div class="h-px bg-line" />
                <Row label={uk.done.name} value={name} />
                <Row label={uk.done.phone} value={`+380 ${formatPhoneDigits(phone)}`} />
            </dl>

            <a href={booking.manage_url} class="flex h-13 w-full items-center justify-center rounded-2xl border-2 border-line bg-surface text-base font-bold text-ink">
                {uk.done.reschedule}
            </a>
            <a href={booking.manage_url} class="text-sm font-semibold text-muted underline">
                {uk.done.cancel}
            </a>
        </main>
    );
}

function Row({ label, value }: { label: string; value: string }) {
    return (
        <div class="flex justify-between gap-3">
            <dt class="text-muted">{label}</dt>
            <dd class="text-right font-bold">{value}</dd>
        </div>
    );
}
