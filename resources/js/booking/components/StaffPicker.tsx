import type { ComponentChildren } from 'preact';
import type { Staff } from '../bootstrap';
import type { Quote } from '../catalog';
import { formatPrice } from '../format';
import { uk } from '../lang/uk';
import { People } from './Icons';

type Props = {
    /** Майстри, що виконують обраний вибір. */
    staff: readonly Staff[];
    /** Пропонувати «Будь-який вільний» (арх. 6.4, 11.6). */
    offerAny: boolean;
    /** null — «будь-який вільний». */
    selected: string | null;
    /** Ціна вибору для кожного майстра; ключ '' — для «будь-якого». */
    quotes: ReadonlyMap<string, Quote | null>;
    currency: string;
    onPick: (staffId: string | null) => void;
};

/** Рядок майстрів студії (арх. 11.6): «Будь-який вільний» (типово) і ті, хто виконує вибрану послугу, з їхніми цінами. */
export function StaffPicker({ staff, offerAny, selected, quotes, currency, onPick }: Props) {
    return (
        <section class="flex flex-col gap-3" aria-labelledby="staff-heading">
            <h2 id="staff-heading" class="text-lg font-bold">
                {uk.staff.heading}
            </h2>
            <div class="-mx-5 flex gap-2 overflow-x-auto px-5 pb-1">
                {offerAny && <Choice label={uk.staff.any} avatar={<People class="size-6" />} quoted={quotes.get('') ?? null} currency={currency} selected={selected === null} onPick={() => onPick(null)} />}
                {staff.map((member) => (
                    <Choice
                        key={member.id}
                        label={member.display_name}
                        avatar={initials(member.display_name)}
                        quoted={quotes.get(member.id) ?? null}
                        currency={currency}
                        selected={selected === member.id}
                        onPick={() => onPick(member.id)}
                    />
                ))}
            </div>
        </section>
    );
}

function Choice({ label, avatar, quoted, currency, selected, onPick }: { label: string; avatar: ComponentChildren; quoted: Quote | null; currency: string; selected: boolean; onPick: () => void }) {
    return (
        <button
            type="button"
            aria-pressed={selected}
            onClick={onPick}
            class={`flex w-24 shrink-0 flex-col items-center gap-1.5 rounded-2xl border-2 px-2 pt-3 pb-2 text-center ${selected ? 'border-accent bg-accent-soft' : 'border-line bg-surface'}`}
        >
            <span aria-hidden="true" class={`flex size-12 items-center justify-center rounded-full text-base font-bold ${selected ? 'bg-accent text-on-accent' : 'bg-page text-muted'}`}>
                {avatar}
            </span>
            <span class="w-full text-xs leading-tight font-bold text-ink">{label}</span>
            {quoted !== null && <span class="text-xs text-muted">{formatPrice(quoted.priceAmount, currency, quoted.priceIsFrom)}</span>}
        </button>
    );
}

/** «Олена Коваль» → «ОК», «Марія» → «М». */
function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter((word) => word !== '')
        .slice(0, 2)
        .map((word) => word[0]?.toUpperCase() ?? '')
        .join('');
}
