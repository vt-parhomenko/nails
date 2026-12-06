import type { ComponentChildren } from 'preact';
import { monthCells } from '../dates';
import { formatDayAria, formatMonthLabel } from '../format';
import { uk } from '../lang/uk';
import type { Remote } from '../remote';
import { ChevronLeft, ChevronRight } from './Icons';

type Props = {
    month: string;
    months: readonly string[];
    today: string;
    days: Remote<ReadonlySet<string>>;
    selected: string | null;
    onMonth: (month: string) => void;
    onPick: (date: string) => void;
    onRetry: () => void;
};

/** Місяць з днями, де є вільні вікна (дані з /availability/days): інші дні неактивні (арх. 11.4). */
export function Calendar({ month, months, today, days, selected, onMonth, onPick, onRetry }: Props) {
    const index = months.indexOf(month);
    const prev = months[index - 1];
    const next = months[index + 1];
    const available = days.status === 'ready' ? days.data : null;

    return (
        <section class="flex flex-col gap-3" aria-labelledby="calendar-heading">
            <div class="flex items-center justify-between">
                <h2 id="calendar-heading" class="text-lg font-bold">
                    {formatMonthLabel(month)}
                </h2>
                <div class="flex gap-2">
                    <MonthButton label={uk.calendar.prevMonth} target={prev} onMonth={onMonth}>
                        <ChevronLeft />
                    </MonthButton>
                    <MonthButton label={uk.calendar.nextMonth} target={next} onMonth={onMonth}>
                        <ChevronRight />
                    </MonthButton>
                </div>
            </div>

            <div class="grid grid-cols-7 gap-1 text-center text-xs font-semibold text-muted" aria-hidden="true">
                {uk.calendar.weekdays.map((day) => (
                    <div key={day}>{day}</div>
                ))}
            </div>

            <div class="grid grid-cols-7 gap-1">
                {monthCells(month).map((date, i) => {
                    if (date === null) {
                        return <div key={`blank-${i}`} />;
                    }

                    const isOpen = available?.has(date) ?? false;
                    const isSelected = date === selected;

                    return (
                        <button
                            key={date}
                            type="button"
                            disabled={!isOpen}
                            aria-pressed={isSelected}
                            aria-label={formatDayAria(date) + (isOpen ? '' : uk.calendar.unavailableSuffix)}
                            onClick={() => onPick(date)}
                            class={dayClass(isOpen, isSelected, date === today)}
                        >
                            {Number(date.slice(8, 10))}
                        </button>
                    );
                })}
            </div>

            <CalendarStatus days={days} onRetry={onRetry} />
        </section>
    );
}

function dayClass(isOpen: boolean, isSelected: boolean, isToday: boolean): string {
    const base = 'h-11 rounded-xl border-2 text-base';

    if (isSelected) {
        return `${base} border-accent bg-accent font-bold text-on-accent`;
    }

    if (isOpen) {
        return `${base} ${isToday ? 'border-accent' : 'border-line'} bg-surface font-bold text-ink`;
    }

    return `${base} ${isToday ? 'border-accent' : 'border-transparent'} font-medium text-off`;
}

function MonthButton({ label, target, onMonth, children }: { label: string; target: string | undefined; onMonth: (month: string) => void; children: ComponentChildren }) {
    return (
        <button
            type="button"
            aria-label={label}
            disabled={target === undefined}
            onClick={() => target !== undefined && onMonth(target)}
            class="flex size-11 items-center justify-center rounded-xl border border-line bg-surface text-ink disabled:text-line-strong"
        >
            {children}
        </button>
    );
}

function CalendarStatus({ days, onRetry }: { days: Remote<ReadonlySet<string>>; onRetry: () => void }) {
    if (days.status === 'loading') {
        return <p class="text-xs text-muted">{uk.calendar.loading}</p>;
    }

    if (days.status === 'error') {
        return (
            <p class="flex flex-wrap items-center gap-2 text-xs text-danger" role="alert">
                {uk.calendar.loadFailed}
                <button type="button" onClick={onRetry} class="font-bold text-accent underline">
                    {uk.retry}
                </button>
            </p>
        );
    }

    if (days.status === 'ready' && days.data.size === 0) {
        return <p class="text-xs text-muted">{uk.calendar.emptyMonth}</p>;
    }

    return <p class="text-xs text-muted">{uk.calendar.legend}</p>;
}
