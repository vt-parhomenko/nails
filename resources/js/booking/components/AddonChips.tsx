import type { Addon } from '../bootstrap';
import type { Quote } from '../catalog';
import { formatDurationFrom, formatPrice } from '../format';
import { fill, uk } from '../lang/uk';

type Props = {
    serviceName: string;
    addons: readonly Addon[];
    /** Що додає кожна послуга для поточного майстра. */
    quotes: ReadonlyMap<string, Quote | null>;
    selected: readonly string[];
    currency: string;
    onToggle: (addonId: string) => void;
};

/**
 * Додаткові послуги чипами під обраною послугою (арх. 11.4): «+ Дизайн · +20 хв · +150 ₴». Вони змінюють тривалість
 * запису, тому обираються до дати й часу.
 */
export function AddonChips({ serviceName, addons, quotes, selected, currency, onToggle }: Props) {
    if (addons.length === 0) {
        return null;
    }

    return (
        <section class="flex flex-col gap-3" aria-labelledby="addons-heading">
            <h2 id="addons-heading" class="text-base font-bold">
                {uk.addons.heading} <span class="font-semibold text-muted">«{serviceName}»</span>
            </h2>
            <div class="flex flex-wrap gap-2">
                {addons.map((addon) => {
                    const isSelected = selected.includes(addon.id);
                    const quoted = quotes.get(addon.id) ?? null;

                    return (
                        <button
                            key={addon.id}
                            type="button"
                            aria-pressed={isSelected}
                            onClick={() => onToggle(addon.id)}
                            class={`flex min-h-11 flex-col items-start justify-center rounded-xl border-2 px-3 py-1.5 text-left ${isSelected ? 'border-accent bg-accent-soft' : 'border-line bg-surface'}`}
                        >
                            <span class="text-sm font-bold text-ink">{fill(uk.addons.chip, { name: addon.name })}</span>
                            {quoted !== null && <span class="text-xs text-muted">{addsText(quoted, currency)}</span>}
                        </button>
                    );
                })}
            </div>
        </section>
    );
}

function addsText(quoted: Quote, currency: string): string {
    const price = formatPrice(quoted.priceAmount, currency, quoted.priceIsFrom);

    return quoted.durationMin > 0 ? fill(uk.addons.adds, { duration: formatDurationFrom(quoted.durationMin, quoted.durationVaries), price }) : fill(uk.addons.addsPriceOnly, { price });
}
