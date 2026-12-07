import { useEffect } from 'preact/hooks';
import type { Slot } from '../api';
import type { Bootstrap } from '../bootstrap';
import { addonQuote, availableAddons, offersAnyStaff, quote, serviceOf, staffChoices, type Quote, type Selection } from '../catalog';
import { formatDayLabel, formatDurationFrom, formatSelectionName, formatTimeRange } from '../format';
import { fill, uk } from '../lang/uk';
import type { Platform } from '../platform';
import type { Remote } from '../remote';
import { AddonChips } from './AddonChips';
import { Calendar } from './Calendar';
import { Clock } from './Icons';
import { ServiceCard } from './ServiceCard';
import { SlotsGrid } from './SlotsGrid';
import { StaffPicker } from './StaffPicker';

type Props = {
    boot: Bootstrap;
    platform: Platform;
    selection: Selection;
    /** Ціна й тривалість вибору (для «будь-якого» — найменші). */
    quoted: Quote | null;
    month: string;
    months: readonly string[];
    today: string;
    lastDay: string;
    days: Remote<ReadonlySet<string>>;
    date: string | null;
    slots: Remote<Slot[]>;
    slot: Slot | null;
    onService: (id: string) => void;
    onToggleAddon: (id: string) => void;
    onStaff: (id: string | null) => void;
    onMonth: (month: string) => void;
    onDate: (date: string) => void;
    onSlot: (slot: Slot) => void;
    onRetryDays: () => void;
    onRetrySlots: () => void;
    onNext: () => void;
};

/** Крок 1 «Вибір» (арх. 11.4): послуга (+ додаткові) → майстер (студія) → календар → вікна, липка панель з «Далі». */
export function PickStep(props: Props) {
    const { boot, platform, selection, onNext } = props;
    const currency = boot.tenant.currency;
    const service = serviceOf(boot, selection.serviceId);
    const addons = availableAddons(boot, selection);
    const isCombo = service?.kind === 'combo';
    const ready = props.date !== null && props.slot !== null;
    const summary =
        props.slot !== null ? `${formatDayLabel(props.date ?? '')} · ${formatTimeRange(props.slot.start, props.slot.end)}` : props.date !== null ? `${formatDayLabel(props.date)} · ${uk.summary.pickTime}` : uk.summary.pickDateTime;
    const addonNames = selection.addonIds.map((id) => boot.addons.find((addon) => addon.id === id)?.name ?? '');

    const staffQuotes = new Map<string, Quote | null>(staffChoices(boot, selection).map((member) => [member.id, quote(boot, selection.serviceId, selection.addonIds, member.id)]));
    staffQuotes.set('', quote(boot, selection.serviceId, selection.addonIds, null));

    // «Далі» — кнопка сторінки або кнопка середовища (Telegram MainButton, арх. 11.2).
    useEffect(() => {
        platform.setPrimaryAction({ label: uk.summary.next, enabled: ready, busy: false, onClick: onNext });
    });
    useEffect(() => () => platform.setPrimaryAction(null), [platform]);

    return (
        <>
            <main class="flex flex-1 flex-col gap-5 px-5 pt-2 pb-5">
                <section class="flex flex-col gap-3" aria-labelledby="services-heading">
                    <h2 id="services-heading" class="text-lg font-bold">
                        {uk.services.heading}
                    </h2>
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        {boot.services.map((s) => (
                            <ServiceCard key={s.id} service={s} quoted={quote(boot, s.id, [], selection.staffId)} currency={currency} selected={s.id === selection.serviceId} onPick={props.onService} />
                        ))}
                    </div>
                </section>

                {service !== undefined && (
                    <AddonChips
                        serviceName={service.name}
                        addons={addons}
                        quotes={new Map(addons.map((addon) => [addon.id, addonQuote(boot, selection, addon.id)]))}
                        selected={selection.addonIds}
                        currency={currency}
                        onToggle={props.onToggleAddon}
                    />
                )}

                {boot.staff.length > 1 && (
                    <StaffPicker staff={staffChoices(boot, selection)} offerAny={offersAnyStaff(boot)} selected={selection.staffId} quotes={staffQuotes} currency={currency} onPick={props.onStaff} />
                )}

                <Calendar
                    month={props.month}
                    months={props.months}
                    today={props.today}
                    lastDay={props.lastDay}
                    days={props.days}
                    selected={props.date}
                    onMonth={props.onMonth}
                    onPick={props.onDate}
                    onRetry={props.onRetryDays}
                />

                <section class="flex flex-col gap-3" aria-labelledby="slots-heading">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 id="slots-heading" class="text-lg font-bold">
                            {uk.slots.heading}
                        </h2>
                        {props.date !== null && <span class="text-sm text-muted">{formatDayLabel(props.date)}</span>}
                    </div>
                    {isCombo && props.quoted !== null && (
                        <p class="flex items-start gap-2.5 rounded-2xl bg-accent-soft px-3.5 py-3 text-sm leading-normal">
                            <Clock class="mt-0.5 size-5 shrink-0 text-accent" />
                            <span>{fill(uk.slots.comboHint, { name: service.name, duration: formatDurationFrom(props.quoted.durationMin, props.quoted.durationVaries) })}</span>
                        </p>
                    )}
                    <SlotsGrid date={props.date} slots={props.slots} selected={props.slot} showRange={isCombo} onPick={props.onSlot} onRetry={props.onRetrySlots} />
                </section>
            </main>

            <div class="sticky bottom-0 flex flex-col gap-3 border-t border-line bg-surface px-5 pt-3 pb-safe">
                <div class="flex items-center justify-between gap-3">
                    <span class="min-w-0 truncate text-sm text-muted">{service !== undefined && formatSelectionName(service.name, addonNames)}</span>
                    <span class={`shrink-0 text-base font-bold ${ready ? 'text-ink' : 'text-muted'}`}>{summary}</span>
                </div>
                {!platform.hasNativeControls && (
                    <button type="button" disabled={!ready} onClick={onNext} class="h-13 rounded-2xl bg-accent text-base font-bold text-on-accent disabled:bg-idle disabled:text-on-idle">
                        {uk.summary.next}
                    </button>
                )}
            </div>
        </>
    );
}
