import { useEffect, useState } from 'preact/hooks';
import type { Alternative, Slot } from '../api';
import { Calendar } from '../components/Calendar';
import { SlotsGrid } from '../components/SlotsGrid';
import { addDays, dateOfMoment, monthOf, monthRange, monthsBetween } from '../dates';
import { formatDayLabel, formatSelectionName, formatSlot } from '../format';
import { fill, uk } from '../lang/uk';
import { ukManage } from '../lang/uk-manage';
import type { Platform } from '../platform';
import { useRemote } from '../remote';
import { failureText } from './DetailsView';
import { fetchRescheduleDays, fetchRescheduleSlots, rescheduleAppointment, type ManagedAppointment } from './api';

type Props = {
    appointment: ManagedAppointment;
    apiUrl: string;
    platform: Platform;
    today: string;
    horizonDays: number;
    onRescheduled: (appointment: ManagedAppointment) => void;
};

/** Повідомлення під вікнами: 409 з альтернативами сервера або текст помилки. */
type Notice = { kind: 'slot_taken' | 'slot_not_offered'; alternatives: Alternative[] } | { kind: 'text'; text: string };

/**
 * «Змінити час» (арх. 11.5): крок вибору часу з тими самими правилами, що на сторінці запису (календар з днями
 * /b/{code}/days, вікна /b/{code}/slots, динамічна легенда), для тих самих послуг і майстра. Вікна пораховано без
 * самого запису, тож його нинішній час теж серед вікон — він позначений і не відправляється.
 */
export function RescheduleView({ appointment: a, apiUrl, platform, today, horizonDays, onRescheduled }: Props) {
    const lastDay = addDays(today, horizonDays);
    const months = monthsBetween(today, lastDay);
    const currentDate = dateOfMoment(a.starts_at);

    const [month, setMonth] = useState(() => (months.includes(monthOf(currentDate)) ? monthOf(currentDate) : monthOf(today)));
    const [date, setDate] = useState<string | null>(null);
    const [slot, setSlot] = useState<Slot | null>(null);
    const [sending, setSending] = useState(false);
    const [notice, setNotice] = useState<Notice | null>(null);

    const range = monthRange(month, today, lastDay);
    const days = useRemote<ReadonlySet<string>>(range === null ? null : `${range.from}|${range.to}`, async (signal) =>
        new Set(await fetchRescheduleDays(apiUrl, range?.from ?? '', range?.to ?? '', signal)),
    );
    const slots = useRemote<Slot[]>(date, (signal) => fetchRescheduleSlots(apiUrl, date ?? '', signal));

    const pickedSlot = slot !== null && date !== null && dateOfMoment(slot.start) === date && (slots.remote.status !== 'ready' || slots.remote.data.some((s) => s.start === slot.start)) ? slot : null;
    const isCurrent = pickedSlot !== null && pickedSlot.start === a.starts_at;
    const ready = pickedSlot !== null && !isCurrent && !sending;
    const label = sending ? ukManage.sending : pickedSlot === null || isCurrent ? ukManage.submitPickTime : fill(ukManage.submit, { when: formatSlot(pickedSlot.start, pickedSlot.end) });

    async function submit(): Promise<void> {
        if (!ready || pickedSlot === null) {
            return;
        }

        setSending(true);
        setNotice(null);
        const outcome = await rescheduleAppointment(apiUrl, pickedSlot.start);
        setSending(false);

        if (outcome.kind === 'changed') {
            platform.haptic('success');
            onRescheduled(outcome.appointment);

            return;
        }

        platform.haptic('error');

        if (outcome.kind === 'slot_taken' || outcome.kind === 'slot_not_offered') {
            setNotice({ kind: outcome.kind, alternatives: outcome.alternatives });
            days.invalidate();
            slots.invalidate();
        } else {
            setNotice({ kind: 'text', text: failureText(outcome) });
        }
    }

    // Основна дія — кнопка сторінки або кнопка середовища (Telegram MainButton, арх. 11.2).
    useEffect(() => {
        platform.setPrimaryAction({ label, enabled: ready, busy: sending, onClick: () => void submit() });
    });
    useEffect(() => () => platform.setPrimaryAction(null), [platform]);

    function pickAlternative(alternative: Alternative): void {
        const picked = dateOfMoment(alternative.start);
        setMonth(monthOf(picked));
        setDate(picked);
        setSlot({ start: alternative.start, end: alternative.end });
        setNotice(null);
    }

    return (
        <>
            <main class="flex flex-1 flex-col gap-5 px-5 pt-2 pb-5">
                <p class="rounded-2xl bg-accent-soft px-4 py-3 text-sm leading-normal">
                    <span class="font-bold">{formatSelectionName(a.service.name, a.addons.map((addon) => addon.name))}</span>
                    <br />
                    {ukManage.current}: {formatSlot(a.starts_at, a.ends_at)}
                    {a.status === 'pending' && (
                        <>
                            <br />
                            {ukManage.pendingHint}
                        </>
                    )}
                </p>

                <Calendar
                    month={month}
                    months={months}
                    today={today}
                    lastDay={lastDay}
                    days={days.remote}
                    selected={date}
                    onMonth={setMonth}
                    onPick={(picked) => {
                        setDate(picked);
                        setSlot(null);
                        setNotice(null);
                    }}
                    onRetry={days.retry}
                />

                <section class="flex flex-col gap-3" aria-labelledby="slots-heading">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 id="slots-heading" class="text-lg font-bold">
                            {uk.slots.heading}
                        </h2>
                        {date !== null && <span class="text-sm text-muted">{formatDayLabel(date)}</span>}
                    </div>
                    <SlotsGrid date={date} slots={slots.remote} selected={pickedSlot} showRange={false} onPick={setSlot} onRetry={slots.retry} />
                    {isCurrent && <p class="text-sm text-muted">{ukManage.sameTime}</p>}
                </section>

                {notice !== null && (
                    <div role="alert" class="flex flex-col gap-3 rounded-2xl border-2 border-danger bg-surface p-4 text-sm">
                        {notice.kind === 'text' ? (
                            <p>{notice.text}</p>
                        ) : (
                            <>
                                <p>{slotNoticeText(notice.kind, notice.alternatives.length > 0)}</p>
                                {notice.alternatives.map((alternative) => (
                                    <button
                                        key={alternative.start}
                                        type="button"
                                        onClick={() => pickAlternative(alternative)}
                                        class="h-11 rounded-xl border-2 border-line bg-surface px-3 text-left font-semibold"
                                    >
                                        {formatSlot(alternative.start, alternative.end)}
                                    </button>
                                ))}
                            </>
                        )}
                    </div>
                )}
            </main>

            {!platform.hasNativeControls && (
                <div class="sticky bottom-0 flex flex-col gap-3 border-t border-line bg-surface px-5 pt-3 pb-safe">
                    <button type="button" disabled={!ready} onClick={() => void submit()} class="h-13 rounded-2xl bg-accent text-base font-bold text-on-accent disabled:bg-idle disabled:text-on-idle">
                        {label}
                    </button>
                </div>
            )}
        </>
    );
}

function slotNoticeText(kind: 'slot_taken' | 'slot_not_offered', hasAlternatives: boolean): string {
    if (kind === 'slot_taken') {
        return hasAlternatives ? uk.notices.slotTaken : uk.notices.slotTakenNoAlternatives;
    }

    return hasAlternatives ? uk.notices.slotNotOffered : uk.notices.slotNotOfferedNoAlternatives;
}
