import { useEffect, useState } from 'preact/hooks';
import { fetchDays, fetchSlots, type Booking, type Slot } from './api';
import type { Bootstrap } from './bootstrap';
import { defaultStaffId, normalizeSelection, quote, selectionKey, type Selection } from './catalog';
import { ContactsStep } from './components/ContactsStep';
import { DoneStep } from './components/DoneStep';
import { Header } from './components/Header';
import { PickStep } from './components/PickStep';
import { addDays, dateOfMoment, monthOf, monthRange, monthsBetween } from './dates';
import { EMPTY_FORM, type ContactForm } from './form';
import type { Platform } from './platform';
import { useRemote } from './remote';
import { cleanName } from './validation';

type Step = 'pick' | 'contacts' | 'done';

type Props = {
    boot: Bootstrap;
    platform: Platform;
    /** Сьогодні в часовому поясі тенанта (YYYY-MM-DD). */
    today: string;
    /** Послуга з ?s= або перша. */
    initialServiceId: string;
    /** Мітка джерела з ?src=. */
    src: string | null;
};

/** Острівець запису (арх. 11.4, задачі 1.1.7, 1.3.2): «Вибір» → «Контакти» → «Готово». */
export function App({ boot, platform, today, initialServiceId, src }: Props) {
    const lastDay = addDays(today, boot.rules.horizon_days);
    const months = monthsBetween(today, lastDay);

    const [selection, setSelection] = useState<Selection>(() =>
        normalizeSelection(boot, { serviceId: initialServiceId, addonIds: [], staffId: defaultStaffId(boot, initialServiceId) }),
    );
    const [month, setMonth] = useState(monthOf(today));
    const [date, setDate] = useState<string | null>(null);
    const [slot, setSlot] = useState<Slot | null>(null);
    const [step, setStep] = useState<Step>('pick');
    const [form, setForm] = useState<ContactForm>(EMPTY_FORM);
    const [booking, setBooking] = useState<Booking | null>(null);

    const key = selectionKey(selection);
    const query = { service: selection.serviceId, addons: selection.addonIds, staff: selection.staffId };

    // Вільні дні видимого місяця в межах [сьогодні, сьогодні + горизонт]; решту обмежень рахує сервер.
    const range = monthRange(month, today, lastDay);
    const days = useRemote<ReadonlySet<string>>(range === null ? null : `${key}|${range.from}|${range.to}`, async (signal) =>
        new Set(await fetchDays(boot.api_url, { ...query, from: range?.from ?? '', to: range?.to ?? '' }, signal)),
    );

    // Обраний день, на який для нового вибору вікон уже немає, вважаємо не обраним (як у прототипі).
    const dateGone = date !== null && monthOf(date) === month && days.remote.status === 'ready' && !days.remote.data.has(date);
    const shownDate = dateGone ? null : date;

    const slots = useRemote<Slot[]>(shownDate === null ? null : `${key}|${shownDate}`, (signal) => fetchSlots(boot.api_url, { ...query, date: shownDate ?? '' }, signal));

    const pickedSlot =
        slot !== null && shownDate !== null && dateOfMoment(slot.start) === shownDate && (slots.remote.status !== 'ready' || slots.remote.data.some((s) => s.start === slot.start))
            ? slot
            : null;

    // «Назад» кроку «Контакти» — кнопка в шапці й системна «Назад» (WebPlatform: запис в історії браузера).
    useEffect(() => {
        platform.setBack(step === 'contacts' ? () => setStep('pick') : null);
    }, [platform, step]);

    useEffect(() => {
        window.scrollTo(0, 0);
    }, [step]);

    useEffect(() => {
        platform.ready();
    }, [platform]);

    function choose(update: Partial<Selection>): void {
        setSelection((current) => normalizeSelection(boot, { ...current, ...update }));
        setSlot(null);
    }

    function toContacts(): void {
        if (pickedSlot === null) {
            return;
        }

        setSlot(pickedSlot);
        setStep('contacts');
    }

    function pickAlternative(alternative: Slot): void {
        setDate(dateOfMoment(alternative.start));
        setMonth(monthOf(dateOfMoment(alternative.start)));
        setSlot(alternative);
    }

    return (
        <>
            <Header tenantName={boot.tenant.name} onBack={step === 'contacts' && !platform.hasNativeControls ? () => setStep('pick') : undefined} />

            {step === 'done' && booking !== null ? (
                <DoneStep booking={booking} platform={platform} tenantName={boot.tenant.name} name={cleanName(form.name)} phone={form.phone} showStaff={boot.staff.length > 1} />
            ) : step === 'contacts' && slot !== null ? (
                <ContactsStep
                    boot={boot}
                    platform={platform}
                    selection={selection}
                    slot={slot}
                    src={src}
                    form={form}
                    onForm={(update) => setForm((current) => ({ ...current, ...update }))}
                    onBack={() => setStep('pick')}
                    onSlotTaken={() => {
                        days.invalidate();
                        slots.invalidate();
                    }}
                    onAlternative={pickAlternative}
                    onBooked={(created) => {
                        setBooking(created);
                        setStep('done');
                    }}
                />
            ) : (
                <PickStep
                    boot={boot}
                    platform={platform}
                    selection={selection}
                    quoted={quote(boot, selection.serviceId, selection.addonIds, selection.staffId)}
                    month={month}
                    months={months}
                    today={today}
                    lastDay={lastDay}
                    days={days.remote}
                    date={shownDate}
                    slots={slots.remote}
                    slot={pickedSlot}
                    onService={(id) => choose({ serviceId: id, addonIds: [] })}
                    onToggleAddon={(id) => choose({ addonIds: selection.addonIds.includes(id) ? selection.addonIds.filter((a) => a !== id) : [...selection.addonIds, id] })}
                    onStaff={(id) => choose({ staffId: id })}
                    onMonth={setMonth}
                    onDate={(picked) => {
                        setDate(picked);
                        setSlot(null);
                    }}
                    onSlot={setSlot}
                    onRetryDays={days.retry}
                    onRetrySlots={slots.retry}
                    onNext={toContacts}
                />
            )}
        </>
    );
}
