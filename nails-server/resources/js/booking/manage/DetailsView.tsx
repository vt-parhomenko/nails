import { useEffect, useState } from 'preact/hooks';
import { ContactLinks } from '../components/ContactLinks';
import { DetailRow } from '../components/DetailRow';
import { CalendarPlus } from '../components/Icons';
import { dateOfMoment } from '../dates';
import { formatDayLabel, formatMoney, formatSelectionName, formatTimeRange } from '../format';
import { buildIcs, hostOf, ICS_MIME_TYPE } from '../ics';
import { fill, uk } from '../lang/uk';
import { ukManage } from '../lang/uk-manage';
import type { Platform } from '../platform';
import { cancelAppointment, isActive, type ChangeOutcome, type ManagedAppointment } from './api';

/** Повідомлення над карткою: результат дії (success) чи помилка (error). */
export type Notice = { kind: 'success' | 'error'; text: string };

type Props = {
    appointment: ManagedAppointment;
    apiUrl: string;
    platform: Platform;
    pageUrl: string;
    notice: Notice | null;
    onNotice: (notice: Notice | null) => void;
    onCancelled: (appointment: ManagedAppointment) => void;
    onReschedule: () => void;
};

/**
 * Запис за посиланням (арх. 11.5): статус, деталі, «Змінити час», «Додати в календар», «Скасувати запис» (з
 * підтвердженням) і контакти майстра. Запис, що почався чи вже не активний, онлайн не змінюється — лише через майстра.
 */
export function DetailsView({ appointment: a, apiUrl, platform, pageUrl, notice, onNotice, onCancelled, onReschedule }: Props) {
    const [cancelling, setCancelling] = useState(false);
    const addonNames = a.addons.map((addon) => addon.name);
    const active = isActive(a);
    const rows: Array<[string, string]> = [
        [uk.done.service, a.service.name],
        ...(addonNames.length > 0 ? ([[uk.done.addons, addonNames.join(', ')]] as Array<[string, string]>) : []),
        ...(a.show_staff && a.staff.display_name !== null ? ([[uk.done.staff, a.staff.display_name]] as Array<[string, string]>) : []),
        [uk.done.date, formatDayLabel(dateOfMoment(a.starts_at))],
        [uk.done.time, formatTimeRange(a.starts_at, a.ends_at)],
        [uk.done.price, formatMoney(a.total_price_amount, a.currency)],
    ];

    useEffect(() => {
        platform.setPrimaryAction(null);
    }, [platform]);

    async function cancel(): Promise<void> {
        if (cancelling || !(await platform.confirm(ukManage.cancelConfirm))) {
            return;
        }

        setCancelling(true);
        onNotice(null);
        const outcome = await cancelAppointment(apiUrl);
        setCancelling(false);

        if (outcome.kind === 'changed') {
            platform.haptic('success');
            onCancelled(outcome.appointment);
        } else {
            onNotice({ kind: 'error', text: failureText(outcome) });
        }
    }

    function addToCalendar(): void {
        platform.downloadFile({
            name: fill(uk.done.icsFileName, { date: dateOfMoment(a.starts_at) }),
            mimeType: ICS_MIME_TYPE,
            content: buildIcs({
                uid: `${a.public_id}@${hostOf(pageUrl)}`,
                start: a.starts_at,
                end: a.ends_at,
                summary: fill(uk.done.icsSummary, { service: formatSelectionName(a.service.name, addonNames), tenant: a.tenant.name }),
                description: [
                    ...(a.show_staff && a.staff.display_name !== null ? [fill(uk.done.icsStaff, { name: a.staff.display_name })] : []),
                    fill(uk.done.icsManage, { url: pageUrl }),
                ].join('\n'),
                url: pageUrl,
                tentative: a.status === 'pending',
            }),
        });
    }

    return (
        <main class="flex flex-1 flex-col gap-4 px-5 pt-2 pb-10">
            {notice !== null && (
                <p role={notice.kind === 'error' ? 'alert' : 'status'} class={`rounded-2xl border-2 bg-surface p-4 text-sm ${notice.kind === 'error' ? 'border-danger' : 'border-accent'}`}>
                    {notice.text}
                </p>
            )}

            <section class="flex flex-col gap-3 rounded-2xl border border-line bg-surface p-5" aria-labelledby="appointment-status">
                <h2 id="appointment-status" class={`text-xl font-extrabold ${active ? 'text-ink' : 'text-muted'}`}>
                    {ukManage.status[a.status]}
                </h2>
                <dl class="flex flex-col gap-3 text-sm">
                    {rows.map(([label, value]) => (
                        <DetailRow key={label} label={label} value={value} />
                    ))}
                </dl>
            </section>

            {a.can_reschedule && (
                <button type="button" onClick={onReschedule} class="h-13 rounded-2xl bg-accent text-base font-bold text-on-accent">
                    {ukManage.reschedule}
                </button>
            )}

            {active && (
                <button type="button" onClick={addToCalendar} class="flex h-13 items-center justify-center gap-2 rounded-2xl border-2 border-line bg-surface text-base font-bold text-ink">
                    <CalendarPlus />
                    {uk.done.addToCalendar}
                </button>
            )}

            {a.can_cancel && (
                <button type="button" onClick={() => void cancel()} disabled={cancelling} class="h-13 rounded-2xl border-2 border-danger bg-surface text-base font-bold text-danger disabled:opacity-60">
                    {cancelling ? ukManage.cancelling : ukManage.cancel}
                </button>
            )}

            {active && !a.can_cancel && <p class="text-sm text-muted">{ukManage.started}</p>}

            {!active && (
                <a href={a.tenant.booking_path} class="flex h-13 items-center justify-center rounded-2xl bg-accent text-base font-bold text-on-accent">
                    {ukManage.bookAgain}
                </a>
            )}

            {(a.contacts.phone !== null || a.contacts.instagram !== null || a.contacts.viber !== null) && (
                <section class="flex flex-col gap-2 pt-2 text-sm" aria-labelledby="contacts-heading">
                    <h2 id="contacts-heading" class="text-base font-bold">
                        {ukManage.contactsHeading}
                    </h2>
                    <ContactLinks contacts={a.contacts} platform={platform} />
                </section>
            )}
        </main>
    );
}

/** Текст для невдалого скасування чи перенесення (409 показує свої альтернативи окремо). */
export function failureText(outcome: Exclude<ChangeOutcome, { kind: 'changed' }>): string {
    switch (outcome.kind) {
        case 'not_allowed':
            return outcome.detail ?? ukManage.notAllowed;
        case 'gone':
            return ukManage.gone;
        case 'rate_limited':
            return uk.notices.rateLimited;
        case 'network':
            return uk.notices.network;
        case 'slot_taken':
            return uk.notices.slotTakenNoAlternatives;
        case 'slot_not_offered':
            return uk.notices.slotNotOfferedNoAlternatives;
        default:
            return uk.notices.failed;
    }
}
