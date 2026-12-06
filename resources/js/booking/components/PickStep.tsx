import type { ComponentChildren } from 'preact';
import type { Slot } from '../api';
import type { Service, Staff } from '../bootstrap';
import { formatDayLabel, formatDuration, formatPrice, formatTimeRange } from '../format';
import { timeOfMoment } from '../dates';
import { uk } from '../lang/uk';
import type { Remote } from '../remote';
import { Calendar } from './Calendar';

type Props = {
    currency: string;
    services: readonly Service[];
    staff: readonly Staff[];
    serviceId: string;
    staffId: string;
    month: string;
    months: readonly string[];
    today: string;
    days: Remote<ReadonlySet<string>>;
    date: string | null;
    slots: Remote<Slot[]>;
    slot: Slot | null;
    onService: (id: string) => void;
    onStaff: (id: string) => void;
    onMonth: (month: string) => void;
    onDate: (date: string) => void;
    onSlot: (slot: Slot) => void;
    onRetryDays: () => void;
    onRetrySlots: () => void;
    onNext: () => void;
};

/** Крок 1 «Вибір» (арх. 11.4): послуга → (майстер) → календар → вікна, липка панель з підсумком і «Далі». */
export function PickStep(props: Props) {
    const service = props.services.find((s) => s.id === props.serviceId);
    const ready = props.date !== null && props.slot !== null;
    const summary = props.slot !== null ? `${formatDayLabel(props.date ?? '')} · ${formatTimeRange(props.slot.start, props.slot.end)}` : props.date !== null ? `${formatDayLabel(props.date)} · ${uk.summary.pickTime}` : uk.summary.pickDateTime;

    return (
        <>
            <main class="flex flex-1 flex-col gap-5 px-5 pt-2 pb-5">
                <section class="flex flex-col gap-3" aria-labelledby="services-heading">
                    <h2 id="services-heading" class="text-lg font-bold">
                        {uk.services.heading}
                    </h2>
                    <div class="grid grid-cols-2 gap-2">
                        {props.services.map((s) => (
                            <ServiceCard key={s.id} service={s} currency={props.currency} selected={s.id === props.serviceId} onPick={props.onService} />
                        ))}
                    </div>
                </section>

                {props.staff.length > 1 && (
                    <section class="flex flex-col gap-3" aria-labelledby="staff-heading">
                        <h2 id="staff-heading" class="text-lg font-bold">
                            {uk.staff.heading}
                        </h2>
                        <div class="flex flex-wrap gap-2">
                            {props.staff.map((member) => (
                                <button
                                    key={member.id}
                                    type="button"
                                    aria-pressed={member.id === props.staffId}
                                    onClick={() => props.onStaff(member.id)}
                                    class={`h-11 rounded-xl border-2 px-4 text-sm font-bold ${member.id === props.staffId ? 'border-accent bg-accent-soft' : 'border-line bg-surface'}`}
                                >
                                    {member.display_name}
                                </button>
                            ))}
                        </div>
                    </section>
                )}

                <Calendar month={props.month} months={props.months} today={props.today} days={props.days} selected={props.date} onMonth={props.onMonth} onPick={props.onDate} onRetry={props.onRetryDays} />

                <section class="flex flex-col gap-3" aria-labelledby="slots-heading">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 id="slots-heading" class="text-lg font-bold">
                            {uk.slots.heading}
                        </h2>
                        {props.date !== null && <span class="text-sm text-muted">{formatDayLabel(props.date)}</span>}
                    </div>
                    <SlotsGrid date={props.date} slots={props.slots} selected={props.slot} onPick={props.onSlot} onRetry={props.onRetrySlots} />
                </section>
            </main>

            <div class="sticky bottom-0 flex flex-col gap-3 border-t border-line bg-surface px-5 pt-3 pb-safe">
                <div class="flex items-center justify-between gap-3">
                    <span class="min-w-0 truncate text-sm text-muted">{service?.name}</span>
                    <span class={`shrink-0 text-base font-bold ${ready ? 'text-ink' : 'text-muted'}`}>{summary}</span>
                </div>
                <button type="button" disabled={!ready} onClick={props.onNext} class="h-13 rounded-2xl bg-accent text-base font-bold text-on-accent disabled:bg-idle disabled:text-on-idle">
                    {uk.summary.next}
                </button>
            </div>
        </>
    );
}

function ServiceCard({ service, currency, selected, onPick }: { service: Service; currency: string; selected: boolean; onPick: (id: string) => void }) {
    return (
        <button
            type="button"
            aria-pressed={selected}
            onClick={() => onPick(service.id)}
            class={`flex min-h-27 flex-col justify-between gap-2 rounded-2xl border-2 px-3 py-3 text-left text-ink ${selected ? 'border-accent bg-accent-soft' : 'border-line bg-surface'}`}
        >
            <span class="text-sm leading-snug font-bold">{service.name}</span>
            <span class="flex flex-col gap-0.5">
                <span class="text-xs text-muted">{formatDuration(service.duration_min)}</span>
                <span class="text-sm font-extrabold">{formatPrice(service.price_amount, currency, service.price_is_from)}</span>
            </span>
        </button>
    );
}

function SlotsGrid({ date, slots, selected, onPick, onRetry }: { date: string | null; slots: Remote<Slot[]>; selected: Slot | null; onPick: (slot: Slot) => void; onRetry: () => void }) {
    if (date === null) {
        return <Placeholder>{uk.slots.pickDate}</Placeholder>;
    }

    if (slots.status === 'error') {
        return (
            <Placeholder>
                <span role="alert" class="text-danger">
                    {uk.slots.loadFailed}
                </span>{' '}
                <button type="button" onClick={onRetry} class="font-bold text-accent underline">
                    {uk.retry}
                </button>
            </Placeholder>
        );
    }

    if (slots.status !== 'ready') {
        return <Placeholder>{uk.slots.loading}</Placeholder>;
    }

    if (slots.data.length === 0) {
        return <Placeholder>{uk.slots.empty}</Placeholder>;
    }

    return (
        <div class="grid grid-cols-4 gap-2">
            {slots.data.map((slot) => {
                const isSelected = selected?.start === slot.start;

                return (
                    <button
                        key={slot.start}
                        type="button"
                        aria-pressed={isSelected}
                        aria-label={formatTimeRange(slot.start, slot.end)}
                        onClick={() => onPick(slot)}
                        class={`h-12 rounded-xl border-2 text-base font-semibold ${isSelected ? 'border-accent bg-accent text-on-accent' : 'border-line bg-surface text-ink'}`}
                    >
                        {timeOfMoment(slot.start)}
                    </button>
                );
            })}
        </div>
    );
}

function Placeholder({ children }: { children: ComponentChildren }) {
    return <div class="rounded-2xl border-2 border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">{children}</div>;
}
