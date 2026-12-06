import { useEffect } from 'preact/hooks';
import type { Booking } from '../api';
import { dateOfMoment } from '../dates';
import { formatDayLabel, formatMoney, formatSelectionName, formatTimeRange } from '../format';
import { buildIcs, ICS_MIME_TYPE } from '../ics';
import { fill, uk } from '../lang/uk';
import type { Platform } from '../platform';
import { formatPhoneDigits } from '../validation';
import { CalendarPlus, Check } from './Icons';

type Props = {
    booking: Booking;
    platform: Platform;
    tenantName: string;
    name: string;
    /** 9 цифр після +380. */
    phone: string;
    showStaff: boolean;
};

/**
 * Крок 3 «Готово» (арх. 11.4): деталі запису, «Додати в календар» (.ics, складається тут же з відповіді сервера),
 * «Змінити час» і «Скасувати запис» — на /b/{code} (manage_url; сторінка — задача 1.3.3). Кнопка Telegram — етап 2.
 */
export function DoneStep({ booking, platform, tenantName, name, phone, showStaff }: Props) {
    const addonNames = (booking.addons ?? []).map((addon) => addon.name);
    const rows: Array<[string, string]> = [
        [uk.done.service, booking.service.name],
        ...(addonNames.length > 0 ? ([[uk.done.addons, addonNames.join(', ')]] as Array<[string, string]>) : []),
        ...(showStaff ? ([[uk.done.staff, booking.staff.display_name]] as Array<[string, string]>) : []),
        [uk.done.date, formatDayLabel(dateOfMoment(booking.starts_at))],
        [uk.done.time, formatTimeRange(booking.starts_at, booking.ends_at)],
        [uk.done.price, formatMoney(booking.total_price_amount, booking.currency)],
    ];

    useEffect(() => {
        platform.setPrimaryAction(null);
    }, [platform]);

    function addToCalendar(): void {
        const description = [...(showStaff ? [fill(uk.done.icsStaff, { name: booking.staff.display_name })] : []), fill(uk.done.icsManage, { url: booking.manage_url })].join('\n');

        platform.downloadFile({
            name: fill(uk.done.icsFileName, { date: dateOfMoment(booking.starts_at) }),
            mimeType: ICS_MIME_TYPE,
            content: buildIcs({
                uid: `${booking.public_id}@${hostOf(booking.manage_url)}`,
                start: booking.starts_at,
                end: booking.ends_at,
                summary: fill(uk.done.icsSummary, { service: formatSelectionName(booking.service.name, addonNames), tenant: tenantName }),
                description,
                url: booking.manage_url,
                tentative: booking.status === 'pending',
            }),
        });
    }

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

            <button type="button" onClick={addToCalendar} class="flex h-13 w-full items-center justify-center gap-2 rounded-2xl bg-accent text-base font-bold text-on-accent">
                <CalendarPlus />
                {uk.done.addToCalendar}
            </button>
            <a href={booking.manage_url} class="flex h-13 w-full items-center justify-center rounded-2xl border-2 border-line bg-surface text-base font-bold text-ink">
                {uk.done.reschedule}
            </a>
            <a href={booking.manage_url} class="text-sm font-semibold text-muted underline">
                {uk.done.cancel}
            </a>
        </main>
    );
}

/** Домен для UID події (RFC 5545 радить «id@домен»). */
function hostOf(url: string): string {
    try {
        return new URL(url).host;
    } catch {
        return 'booking';
    }
}

function Row({ label, value }: { label: string; value: string }) {
    return (
        <div class="flex justify-between gap-3">
            <dt class="text-muted">{label}</dt>
            <dd class="text-right font-bold">{value}</dd>
        </div>
    );
}
