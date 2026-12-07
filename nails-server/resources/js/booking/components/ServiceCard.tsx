import type { Service } from '../bootstrap';
import { discountPercent, type Quote } from '../catalog';
import { formatDurationFrom, formatMoney, formatPrice } from '../format';
import { fill, uk } from '../lang/uk';

type Props = {
    service: Service;
    /** Ціна й тривалість для поточного майстра (для «будь-якого» — найменші, «від …»). */
    quoted: Quote | null;
    currency: string;
    selected: boolean;
    onPick: (id: string) => void;
};

/** Картка послуги (арх. 11.4): назва, тривалість, ціна; комбо дешевше за складові — бейдж знижки й стара ціна. */
export function ServiceCard({ service, quoted, currency, selected, onPick }: Props) {
    const durationMin = quoted?.durationMin ?? service.duration_min;
    const price = formatPrice(quoted?.priceAmount ?? service.price_amount, currency, quoted?.priceIsFrom ?? service.price_is_from);
    const discount = discountPercent(quoted);

    return (
        <button
            type="button"
            aria-pressed={selected}
            onClick={() => onPick(service.id)}
            class={`relative flex min-h-27 flex-col justify-between gap-2 rounded-2xl border-2 px-3 py-3 text-left text-ink ${selected ? 'border-accent bg-accent-soft' : 'border-line bg-surface'}`}
        >
            <span class="text-sm leading-snug font-bold">{service.name}</span>
            <span class="flex flex-col gap-0.5">
                <span class="text-xs text-muted">{formatDurationFrom(durationMin, quoted?.durationVaries ?? false)}</span>
                <span class={`text-sm font-extrabold ${discount !== null ? 'text-accent' : ''}`}>{price}</span>
                {discount !== null && quoted?.regularPriceAmount != null && (
                    <span class="text-xs text-muted line-through">
                        <span class="sr-only">{uk.services.regularPrice}</span>
                        {formatMoney(quoted.regularPriceAmount, currency)}
                    </span>
                )}
            </span>
            {discount !== null && (
                <span class="absolute -top-2.5 right-2 rounded-full bg-accent px-2 py-0.5 text-xs font-extrabold text-on-accent">{fill(uk.services.discount, { percent: String(discount) })}</span>
            )}
        </button>
    );
}
