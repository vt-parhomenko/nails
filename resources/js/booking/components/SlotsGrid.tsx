import type { ComponentChildren } from 'preact';
import type { Slot } from '../api';
import { timeOfMoment } from '../dates';
import { formatTimeRange } from '../format';
import { uk } from '../lang/uk';
import type { Remote } from '../remote';

type SlotsProps = {
    date: string | null;
    slots: Remote<Slot[]>;
    selected: Slot | null;
    /** Комбо: вікно показується діапазоном «09:00 – 12:00» (арх. 11.4). */
    showRange: boolean;
    onPick: (slot: Slot) => void;
    onRetry: () => void;
};

/** Сітка вільних вікон дня (крок «Вибір», перенесення запису): стани завантаження, помилки й порожнього дня. */
export function SlotsGrid({ date, slots, selected, showRange, onPick, onRetry }: SlotsProps) {
    if (date === null) {
        return <Placeholder>{uk.slots.pickDate}</Placeholder>;
    }

    if (slots.status === 'error') {
        return (
            <Placeholder>
                <span role="alert" class="text-danger">
                    {slots.reason ?? uk.slots.loadFailed}
                </span>{' '}
                {slots.reason === null && (
                    <button type="button" onClick={onRetry} class="font-bold text-accent underline">
                        {uk.retry}
                    </button>
                )}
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
        <div class={`grid gap-2 ${showRange ? 'grid-cols-2' : 'grid-cols-4'}`}>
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
                        {showRange ? `${timeOfMoment(slot.start)} – ${timeOfMoment(slot.end)}` : timeOfMoment(slot.start)}
                    </button>
                );
            })}
        </div>
    );
}

function Placeholder({ children }: { children: ComponentChildren }) {
    return <div class="rounded-2xl border-2 border-dashed border-line-strong px-4 py-5 text-center text-sm text-muted">{children}</div>;
}
