import { useEffect, useState } from 'preact/hooks';
import { fetchDays, fetchSlots, type Booking, type Slot } from './api';
import type { Bootstrap } from './bootstrap';
import { ContactsStep } from './components/ContactsStep';
import { DoneStep } from './components/DoneStep';
import { Header } from './components/Header';
import { PickStep } from './components/PickStep';
import { addDays, dateOfMoment, monthOf, monthRange, monthsBetween } from './dates';
import { EMPTY_FORM, type ContactForm } from './form';
import { useRemote } from './remote';
import { cleanName } from './validation';

type Step = 'pick' | 'contacts' | 'done';

/** Позначка запису історії кроку «Контакти»: системна кнопка «Назад» повертає до вибору часу, а не зі сторінки. */
const HISTORY_MARK = 'bookingContacts';

type Props = {
    boot: Bootstrap;
    /** Сьогодні в часовому поясі тенанта (YYYY-MM-DD). */
    today: string;
    /** Послуга з ?s= або перша. */
    initialServiceId: string;
    /** Мітка джерела з ?src=. */
    src: string | null;
};

/** Острівець запису v0 (арх. 11.4, задача 1.1.7): «Вибір» → «Контакти» → «Готово». */
export function App({ boot, today, initialServiceId, src }: Props) {
    const lastDay = addDays(today, boot.rules.horizon_days);
    const months = monthsBetween(today, lastDay);

    const [serviceId, setServiceId] = useState(initialServiceId);
    const [staffId, setStaffId] = useState(boot.staff[0]?.id ?? '');
    const [month, setMonth] = useState(monthOf(today));
    const [date, setDate] = useState<string | null>(null);
    const [slot, setSlot] = useState<Slot | null>(null);
    const [step, setStep] = useState<Step>('pick');
    const [form, setForm] = useState<ContactForm>(EMPTY_FORM);
    const [booking, setBooking] = useState<Booking | null>(null);

    const service = boot.services.find((s) => s.id === serviceId);
    const staff = boot.staff.find((s) => s.id === staffId);

    // Вільні дні видимого місяця в межах [сьогодні, сьогодні + горизонт]; решту обмежень рахує сервер.
    const range = monthRange(month, today, lastDay);
    const days = useRemote<ReadonlySet<string>>(
        range === null ? null : `${serviceId}|${staffId}|${range.from}|${range.to}`,
        async (signal) => new Set(await fetchDays(boot.api_url, { service: serviceId, staff: staffId, from: range?.from ?? '', to: range?.to ?? '' }, signal)),
    );

    // Обраний день, на який для нової послуги чи майстра вікон уже немає, вважаємо не обраним (як у прототипі).
    const dateGone = date !== null && monthOf(date) === month && days.remote.status === 'ready' && !days.remote.data.has(date);
    const shownDate = dateGone ? null : date;

    const slots = useRemote<Slot[]>(shownDate === null ? null : `${serviceId}|${staffId}|${shownDate}`, (signal) =>
        fetchSlots(boot.api_url, { service: serviceId, staff: staffId, date: shownDate ?? '' }, signal),
    );

    const pickedSlot =
        slot !== null && shownDate !== null && dateOfMoment(slot.start) === shownDate && (slots.remote.status !== 'ready' || slots.remote.data.some((s) => s.start === slot.start))
            ? slot
            : null;

    useEffect(() => {
        const onPop = (): void => {
            if (step === 'contacts') {
                setStep('pick');
            }
        };
        window.addEventListener('popstate', onPop);

        return () => window.removeEventListener('popstate', onPop);
    }, [step]);

    useEffect(() => {
        window.scrollTo(0, 0);
    }, [step]);

    function toContacts(): void {
        if (pickedSlot === null) {
            return;
        }

        setSlot(pickedSlot);
        window.history.pushState({ [HISTORY_MARK]: true }, '');
        setStep('contacts');
    }

    function backToPick(): void {
        const state: unknown = window.history.state;

        if (typeof state === 'object' && state !== null && HISTORY_MARK in state) {
            // popstate поверне крок «Вибір».
            window.history.back();
        } else {
            setStep('pick');
        }
    }

    function pickAlternative(alternative: Slot): void {
        setDate(dateOfMoment(alternative.start));
        setMonth(monthOf(dateOfMoment(alternative.start)));
        setSlot(alternative);
    }

    return (
        <>
            <Header tenantName={boot.tenant.name} onBack={step === 'contacts' ? backToPick : undefined} />

            {step === 'done' && booking !== null ? (
                <DoneStep booking={booking} name={cleanName(form.name)} phone={form.phone} showStaff={boot.staff.length > 1} />
            ) : step === 'contacts' && slot !== null && service !== undefined && staff !== undefined ? (
                <ContactsStep
                    boot={boot}
                    service={service}
                    staff={staff}
                    slot={slot}
                    src={src}
                    form={form}
                    onForm={(update) => setForm((current) => ({ ...current, ...update }))}
                    onBack={backToPick}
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
                    currency={boot.tenant.currency}
                    services={boot.services}
                    staff={boot.staff}
                    serviceId={serviceId}
                    staffId={staffId}
                    month={month}
                    months={months}
                    today={today}
                    days={days.remote}
                    date={shownDate}
                    slots={slots.remote}
                    slot={pickedSlot}
                    onService={(id) => {
                        setServiceId(id);
                        setSlot(null);
                    }}
                    onStaff={(id) => {
                        setStaffId(id);
                        setSlot(null);
                    }}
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
