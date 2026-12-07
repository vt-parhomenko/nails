// Вибір клієнта на кроці «Вибір» (арх. 6.4, 11.4, 11.6; задача 1.3.2): основна послуга чи комбо, додаткові до неї й
// майстер — конкретний або «будь-який вільний» (null). Ціни й тривалість — як у майстрів (staff[].offers bootstrap):
// для «будь-якого» — найменші серед тих, хто виконує весь вибір, і «від …», якщо вони різні. Ті самі правила
// перевіряє сервер (BookingTargets), тож острівець не пропонує вибору, який запит вікон чи запис відхилять.
import type { Addon, Bootstrap, Offer, Service, Staff } from './bootstrap';

export type Selection = {
    serviceId: string;
    /** Порядок — як у послузі (addon_ids). */
    addonIds: readonly string[];
    /** null — «будь-який вільний майстер». */
    staffId: string | null;
};

/** Ціна й тривалість вибору для показу. */
export type Quote = {
    durationMin: number;
    /** У майстрів різна тривалість: показуємо «від …». */
    durationVaries: boolean;
    /** Копійки. */
    priceAmount: number;
    /** «від …»: ціна послуги чи додаткової «від» або в майстрів різні ціни. */
    priceIsFrom: boolean;
    /** Комбо: ціна без знижки (сума складових + додаткові) у того самого майстра; інакше null. */
    regularPriceAmount: number | null;
};

function offerOf(member: Staff, serviceId: string): Offer | undefined {
    return member.offers.find((offer) => offer.service_id === serviceId);
}

export function serviceOf(boot: Bootstrap, serviceId: string): Service | undefined {
    return boot.services.find((service) => service.id === serviceId);
}

function addonOf(boot: Bootstrap, addonId: string): Addon | undefined {
    return boot.addons.find((addon) => addon.id === addonId);
}

/** Майстри, що виконують послугу й усі додаткові (порядок bootstrap — порядок студії). */
export function performersOf(boot: Bootstrap, serviceId: string, addonIds: readonly string[]): Staff[] {
    return boot.staff.filter((member) => [serviceId, ...addonIds].every((id) => offerOf(member, id) !== undefined));
}

/** Чиї ціни показувати: обраного майстра, якщо він виконує вибір, інакше всіх виконавців. */
function pricedBy(boot: Bootstrap, serviceId: string, addonIds: readonly string[], staffId: string | null): Staff[] {
    const performers = performersOf(boot, serviceId, addonIds);
    const chosen = staffId === null ? undefined : performers.find((member) => member.id === staffId);

    return chosen === undefined ? performers : [chosen];
}

/** Чи пропонувати «будь-якого вільного майстра» (студія, кілька майстрів, allow_any_staff). */
export function offersAnyStaff(boot: Bootstrap): boolean {
    return boot.rules.any_staff && boot.staff.length > 1;
}

/** Майстер за замовчуванням для послуги: єдиний (соло), «будь-який вільний» або перший, хто її виконує. */
export function defaultStaffId(boot: Bootstrap, serviceId: string): string | null {
    if (boot.staff.length === 1) {
        return boot.staff[0]?.id ?? null;
    }

    if (offersAnyStaff(boot)) {
        return null;
    }

    return performersOf(boot, serviceId, [])[0]?.id ?? boot.staff[0]?.id ?? null;
}

/**
 * Узгоджений вибір: послуга існує, майстер її виконує (інакше — майстер за замовчуванням), додаткові — лише цієї
 * послуги й лише ті, які разом з уже обраними виконує обраний майстер (для «будь-якого» — хоча б один).
 */
export function normalizeSelection(boot: Bootstrap, selection: Selection): Selection {
    const service = serviceOf(boot, selection.serviceId) ?? boot.services[0];

    if (service === undefined) {
        return selection;
    }

    let staffId = selection.staffId;

    if (staffId === null ? !offersAnyStaff(boot) : !performersOf(boot, service.id, []).some((member) => member.id === staffId)) {
        staffId = defaultStaffId(boot, service.id);
    }

    const addonIds: string[] = [];

    for (const addonId of service.addon_ids) {
        if (selection.addonIds.includes(addonId) && canAdd(boot, service.id, addonIds, addonId, staffId)) {
            addonIds.push(addonId);
        }
    }

    return { serviceId: service.id, addonIds, staffId };
}

function canAdd(boot: Bootstrap, serviceId: string, chosen: readonly string[], addonId: string, staffId: string | null): boolean {
    const performers = performersOf(boot, serviceId, [...chosen, addonId]);

    return staffId === null ? performers.length > 0 : performers.some((member) => member.id === staffId);
}

/** Додаткові, які можна обрати до поточного вибору (обрані теж), у порядку послуги. */
export function availableAddons(boot: Bootstrap, selection: Selection): Addon[] {
    const service = serviceOf(boot, selection.serviceId);

    if (service === undefined) {
        return [];
    }

    return service.addon_ids.flatMap((addonId) => {
        const addon = addonOf(boot, addonId);
        const others = selection.addonIds.filter((id) => id !== addonId);

        return addon !== undefined && canAdd(boot, service.id, others, addonId, selection.staffId) ? [addon] : [];
    });
}

/** Майстри, яких можна обрати для послуги й обраних додаткових. */
export function staffChoices(boot: Bootstrap, selection: Selection): Staff[] {
    return performersOf(boot, selection.serviceId, selection.addonIds);
}

/** Ціна й тривалість послуги з додатковими для обраного майстра (для «будь-якого» — найменші й «від …»). */
export function quote(boot: Bootstrap, serviceId: string, addonIds: readonly string[], staffId: string | null): Quote | null {
    const service = serviceOf(boot, serviceId);
    const ids = [serviceId, ...addonIds];
    const totals = pricedBy(boot, serviceId, addonIds, staffId).map((member) => {
        const offers = ids.map((id) => offerOf(member, id));
        const main = offers[0];
        const extra = offers.slice(1).reduce((sum, offer) => sum + (offer?.price_amount ?? 0), 0);

        return {
            duration: offers.reduce((sum, offer) => sum + (offer?.duration_min ?? 0), 0),
            price: offers.reduce((sum, offer) => sum + (offer?.price_amount ?? 0), 0),
            regular: main?.regular_price_amount == null ? null : main.regular_price_amount + extra,
        };
    });
    const cheapest = totals.reduce<(typeof totals)[number] | undefined>((best, total) => (best === undefined || total.price < best.price ? total : best), undefined);

    if (service === undefined || cheapest === undefined) {
        return null;
    }

    const durations = new Set(totals.map((total) => total.duration));
    const prices = new Set(totals.map((total) => total.price));
    const addonFrom = addonIds.some((id) => addonOf(boot, id)?.price_is_from === true);

    return {
        durationMin: Math.min(...durations),
        durationVaries: durations.size > 1,
        priceAmount: cheapest.price,
        priceIsFrom: service.price_is_from || addonFrom || prices.size > 1,
        regularPriceAmount: cheapest.regular,
    };
}

/** Що додає додаткова послуга до поточного вибору: тривалість і ціна (для «будь-якого» — найменші й «від …»). */
export function addonQuote(boot: Bootstrap, selection: Selection, addonId: string): Quote | null {
    const addon = addonOf(boot, addonId);
    const others = selection.addonIds.filter((id) => id !== addonId);
    const offers = pricedBy(boot, selection.serviceId, [...others, addonId], selection.staffId).flatMap((member) => offerOf(member, addonId) ?? []);

    if (addon === undefined || offers.length === 0) {
        return null;
    }

    const durations = new Set(offers.map((offer) => offer.duration_min));
    const prices = new Set(offers.map((offer) => offer.price_amount));

    return {
        durationMin: Math.min(...durations),
        durationVaries: durations.size > 1,
        priceAmount: Math.min(...prices),
        priceIsFrom: addon.price_is_from || prices.size > 1,
        regularPriceAmount: null,
    };
}

/** Знижка комбо у відсотках (ціна менша за суму складових) або null. */
export function discountPercent(quoted: Quote | null): number | null {
    if (quoted === null || quoted.regularPriceAmount === null || quoted.priceAmount >= quoted.regularPriceAmount) {
        return null;
    }

    const percent = Math.round((1 - quoted.priceAmount / quoted.regularPriceAmount) * 100);

    return percent > 0 ? percent : null;
}

/** Ключ вибору для кешу днів і вікон. */
export function selectionKey(selection: Selection): string {
    return `${selection.serviceId}|${selection.addonIds.join(',')}|${selection.staffId ?? '*'}`;
}
