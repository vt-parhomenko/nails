import { useEffect, useRef, useState } from 'preact/hooks';
import { createBooking, newIdempotencyKey, type Alternative, type Booking, type BookingRequest, type MasterContacts, type Slot } from '../api';
import type { Bootstrap } from '../bootstrap';
import { quote, serviceOf, type Selection } from '../catalog';
import type { ContactForm } from '../form';
import { formatPrice, formatSelectionName, formatSlot } from '../format';
import { fill, uk } from '../lang/uk';
import { cleanName, formatPhoneDigits, nameError, normalizePhoneDigits, phoneE164, phoneError } from '../validation';
import type { Platform } from '../platform';
import { Check } from './Icons';
import { TurnstileWidget } from './TurnstileWidget';

type Props = {
    boot: Bootstrap;
    platform: Platform;
    selection: Selection;
    slot: Slot;
    /** Мітка джерела з ?src= (link, qr, ig) — у appointments.referral_src. */
    src: string | null;
    form: ContactForm;
    onForm: (update: Partial<ContactForm>) => void;
    onBack: () => void;
    /** 409: вікна змінилися — кеш днів і вікон застарів. */
    onSlotTaken: () => void;
    onAlternative: (slot: Slot) => void;
    onBooked: (booking: Booking) => void;
};

type Notice =
    | { kind: 'text'; text: string }
    | { kind: 'slot_taken' | 'slot_not_offered'; alternatives: Alternative[] }
    | { kind: 'contact_master'; contacts: MasterContacts | null }
    | { kind: 'consent_outdated' };

/** Спроба, що обірвалася без відповіді: повтор того самого запиту йде з тим самим Idempotency-Key (арх. 7.8). */
type PendingRetry = { key: string; fingerprint: string };

/** Крок 2 «Контакти» (арх. 11.4): ім'я, телефон із маскою +380, згода, Turnstile, відправка й обробка відповідей. */
export function ContactsStep({ boot, platform, selection, slot, src, form, onForm, onBack, onSlotTaken, onAlternative, onBooked }: Props) {
    const siteKey = boot.turnstile.site_key;
    const [token, setToken] = useState<string | null>(null);
    const [turnstileDown, setTurnstileDown] = useState(false);
    const [resetKey, setResetKey] = useState(0);
    const [sending, setSending] = useState(false);
    const [waiting, setWaiting] = useState(false);
    const [submitted, setSubmitted] = useState(false);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [serverErrors, setServerErrors] = useState<{ name?: string; phone?: string }>({});
    const [pendingRetry, setPendingRetry] = useState<PendingRetry | null>(null);
    const submitWhenTokenRef = useRef(false);
    const formRef = useRef<HTMLFormElement>(null);

    const nameProblem = nameError(form.name);
    const phoneProblem = phoneError(form.phone, boot.phone.operator_codes);
    const shownNameError = ((form.touchedName || submitted) && nameProblem) || serverErrors.name || '';
    const shownPhoneError = ((form.touchedPhone || submitted) && phoneProblem) || serverErrors.phone || '';
    const shownConsentError = submitted && !form.consent ? uk.errors.consentRequired : '';
    const service = serviceOf(boot, selection.serviceId);
    const quoted = quote(boot, selection.serviceId, selection.addonIds, selection.staffId);
    const price = quoted === null ? '' : formatPrice(quoted.priceAmount, boot.tenant.currency, quoted.priceIsFrom);
    const addonNames = selection.addonIds.map((id) => boot.addons.find((addon) => addon.id === id)?.name ?? '');
    const staffName = selection.staffId === null ? uk.staff.anyLong : (boot.staff.find((member) => member.id === selection.staffId)?.display_name ?? '');

    async function send(turnstileToken: string): Promise<void> {
        const body: BookingRequest = {
            service_id: selection.serviceId,
            addon_ids: [...selection.addonIds],
            staff_id: selection.staffId,
            start: slot.start,
            name: cleanName(form.name),
            phone: phoneE164(form.phone),
            consent: { document_version: boot.consent.version },
            src,
            turnstile_token: turnstileToken,
        };
        // Токен Turnstile у відбиток не входить — як і на сервері (арх. 7.8): віджет міг його оновити.
        const fingerprint = JSON.stringify({ ...body, turnstile_token: null });
        const key = pendingRetry?.fingerprint === fingerprint ? pendingRetry.key : newIdempotencyKey();

        setSending(true);
        setNotice(null);
        setServerErrors({});
        const outcome = await createBooking(boot.api_url, body, key);
        setSending(false);

        if (outcome.kind === 'network') {
            // Запит міг і дійти: повтор із тим самим ключем поверне збережену відповідь, а не створить другий запис.
            setPendingRetry({ key, fingerprint });
            setNotice({ kind: 'text', text: uk.notices.network });

            return;
        }

        setPendingRetry(null);

        if (outcome.kind === 'created') {
            onBooked(outcome.booking);

            return;
        }

        // Сервер уже перевірив (і тим «спалив») одноразовий токен або відхилив його: для наступної спроби — новий.
        setToken(null);
        setResetKey((n) => n + 1);

        switch (outcome.kind) {
            case 'slot_taken':
            case 'slot_not_offered':
                onSlotTaken();
                setNotice({ kind: outcome.kind, alternatives: outcome.alternatives });
                break;
            case 'contact_master':
                setNotice({ kind: 'contact_master', contacts: outcome.contacts });
                break;
            case 'invalid':
                handleInvalid(outcome.errors);
                break;
            case 'rate_limited':
                setNotice({ kind: 'text', text: uk.notices.rateLimited });
                break;
            case 'unavailable':
                setNotice({ kind: 'text', text: uk.notices.unavailable });
                break;
            default:
                setNotice({ kind: 'text', text: uk.notices.failed });
        }
    }

    function handleInvalid(errors: Record<string, string[]>): void {
        const name = errors.name?.[0];
        const phone = errors.phone?.[0];
        setServerErrors({ name, phone });

        if (errors.turnstile_token !== undefined) {
            setNotice({ kind: 'text', text: uk.notices.turnstileFailed });
        } else if (errors['consent.document_version'] !== undefined) {
            setNotice({ kind: 'consent_outdated' });
        } else {
            const other = Object.entries(errors).find(([field]) => field !== 'name' && field !== 'phone')?.[1]?.[0];

            if (other !== undefined) {
                setNotice({ kind: 'text', text: other });
            } else if (name === undefined && phone === undefined) {
                setNotice({ kind: 'text', text: uk.notices.failed });
            }
        }
    }

    function handleToken(value: string | null): void {
        setToken(value);

        if (value !== null && submitWhenTokenRef.current) {
            submitWhenTokenRef.current = false;
            setWaiting(false);
            void send(value);
        }
    }

    function submit(event: Event): void {
        event.preventDefault();
        setSubmitted(true);

        if (sending || nameProblem !== '' || phoneProblem !== '' || !form.consent) {
            return;
        }

        if (siteKey !== null && token === null) {
            if (turnstileDown) {
                setNotice({ kind: 'text', text: uk.notices.turnstileUnavailable });
            } else {
                // Віджет ще перевіряє (або чекає дії людини): відправимо, щойно з'явиться токен.
                submitWhenTokenRef.current = true;
                setWaiting(true);
            }

            return;
        }

        void send(token ?? '');
    }

    function openConsent(): void {
        const dialog = document.getElementById('consent-text');

        if (dialog instanceof HTMLDialogElement && typeof dialog.showModal === 'function') {
            dialog.showModal();
        }
    }

    const busy = sending || waiting;
    const buttonLabel = sending ? uk.contacts.sending : waiting ? uk.contacts.waitingForCheck : price === '' ? uk.contacts.submit : fill(uk.contacts.submitWithPrice, { price });

    // «Записатися» — кнопка сторінки або кнопка середовища (Telegram MainButton, арх. 11.2).
    useEffect(() => {
        platform.setPrimaryAction({ label: buttonLabel, enabled: !sending, busy, onClick: () => formRef.current?.requestSubmit() });
    });
    useEffect(() => () => platform.setPrimaryAction(null), [platform]);

    return (
        <form ref={formRef} class="flex flex-1 flex-col" noValidate onSubmit={submit}>
            <main class="flex flex-1 flex-col gap-6 px-5 pt-2 pb-5">
                <div class="flex flex-col gap-1 rounded-2xl border border-line bg-surface px-4 pt-3 pb-4">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-base font-bold">{formatSelectionName(service?.name ?? '', addonNames)}</span>
                        <button type="button" onClick={onBack} class="h-9 shrink-0 px-1 text-sm font-bold text-accent">
                            {uk.contacts.change}
                        </button>
                    </div>
                    <span class="text-sm text-muted">{formatSlot(slot.start, slot.end)}</span>
                    {boot.staff.length > 1 && <span class="text-sm text-muted">{staffName}</span>}
                    <span class="text-sm font-bold">{price}</span>
                </div>

                <div class="flex flex-col gap-1.5">
                    <h2 class="text-xl font-extrabold">{uk.contacts.heading}</h2>
                    <p class="text-sm leading-normal text-muted">{uk.contacts.intro}</p>
                </div>

                <div class="flex flex-col gap-2">
                    <label for="client-name" class="text-sm font-bold">
                        {uk.contacts.nameLabel}
                    </label>
                    <div class={fieldClass(shownNameError !== '')}>
                        <input
                            id="client-name"
                            type="text"
                            autocomplete="given-name"
                            placeholder={uk.contacts.namePlaceholder}
                            value={form.name}
                            aria-invalid={shownNameError !== ''}
                            aria-describedby={shownNameError !== '' ? 'client-name-error' : undefined}
                            onInput={(e) => {
                                onForm({ name: e.currentTarget.value });
                                setServerErrors((current) => ({ ...current, name: undefined }));
                            }}
                            onBlur={(e) => e.currentTarget.value.trim() !== '' && onForm({ touchedName: true })}
                            class="h-full min-w-0 flex-1 bg-transparent text-base text-ink outline-none placeholder:text-faint"
                        />
                    </div>
                    {shownNameError !== '' && (
                        <span id="client-name-error" role="alert" class="text-sm text-danger">
                            {shownNameError}
                        </span>
                    )}
                </div>

                <div class="flex flex-col gap-2">
                    <label for="client-phone" class="text-sm font-bold">
                        {uk.contacts.phoneLabel}
                    </label>
                    <div class={fieldClass(shownPhoneError !== '')}>
                        <span class="mr-3 border-r border-line pr-3 text-base font-semibold text-muted" aria-hidden="true">
                            +380
                        </span>
                        <input
                            id="client-phone"
                            type="tel"
                            inputMode="numeric"
                            autocomplete="tel-national"
                            placeholder={uk.contacts.phonePlaceholder}
                            value={formatPhoneDigits(form.phone)}
                            aria-invalid={shownPhoneError !== ''}
                            aria-describedby={shownPhoneError !== '' ? 'client-phone-error' : 'client-phone-hint'}
                            onInput={(e) => {
                                const digits = normalizePhoneDigits(e.currentTarget.value);
                                // Поле кероване, але однакові цифри не перемальовують його: маску ставимо одразу.
                                e.currentTarget.value = formatPhoneDigits(digits);
                                onForm({ phone: digits });
                                setServerErrors((current) => ({ ...current, phone: undefined }));
                            }}
                            onBlur={() => form.phone !== '' && onForm({ touchedPhone: true })}
                            class="h-full min-w-0 flex-1 bg-transparent text-base tracking-wide text-ink outline-none placeholder:text-faint"
                        />
                        {phoneProblem === '' && (
                            <span class="text-success" role="img" aria-label={uk.contacts.phoneValid}>
                                <Check />
                            </span>
                        )}
                    </div>
                    {shownPhoneError !== '' ? (
                        <span id="client-phone-error" role="alert" class="text-sm text-danger">
                            {shownPhoneError}
                        </span>
                    ) : (
                        <span id="client-phone-hint" class="text-sm text-muted">
                            {uk.contacts.phoneHint}
                        </span>
                    )}
                </div>

                <div class="flex flex-col gap-2">
                    <label class="flex items-start gap-3 text-sm leading-normal">
                        <input
                            type="checkbox"
                            checked={form.consent}
                            aria-invalid={shownConsentError !== ''}
                            onChange={(e) => onForm({ consent: e.currentTarget.checked })}
                            class="mt-0.5 size-5 shrink-0 accent-accent"
                        />
                        <span>
                            {uk.contacts.consentBefore}
                            <button type="button" onClick={openConsent} class="text-accent underline">
                                {uk.contacts.consentLink}
                            </button>
                            {uk.contacts.consentAfter}
                        </span>
                    </label>
                    {shownConsentError !== '' && (
                        <span role="alert" class="text-sm text-danger">
                            {shownConsentError}
                        </span>
                    )}
                </div>

                {siteKey !== null && <TurnstileWidget siteKey={siteKey} resetKey={resetKey} onToken={handleToken} onUnavailable={() => setTurnstileDown(true)} />}

                {notice !== null && (
                    <NoticeBox
                        notice={notice}
                        platform={platform}
                        onAlternative={(alternative) => {
                            setNotice(null);
                            onAlternative(alternative);
                        }}
                        onBack={onBack}
                    />
                )}
            </main>

            {!platform.hasNativeControls && (
                <div class="sticky bottom-0 flex flex-col border-t border-line bg-surface px-5 pt-3 pb-safe">
                    <button type="submit" disabled={sending} aria-busy={busy} class="h-13 rounded-2xl bg-accent text-base font-bold text-on-accent disabled:bg-idle disabled:text-on-idle">
                        {buttonLabel}
                    </button>
                </div>
            )}
        </form>
    );
}

function fieldClass(invalid: boolean): string {
    return `flex h-13 items-center rounded-2xl border-2 bg-surface px-4 focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-accent ${invalid ? 'border-danger' : 'border-line'}`;
}

function NoticeBox({ notice, platform, onAlternative, onBack }: { notice: Notice; platform: Platform; onAlternative: (slot: Slot) => void; onBack: () => void }) {
    return (
        <div role="alert" class="flex flex-col gap-3 rounded-2xl border-2 border-danger bg-surface p-4 text-sm">
            {notice.kind === 'text' && <p>{notice.text}</p>}

            {(notice.kind === 'slot_taken' || notice.kind === 'slot_not_offered') && (
                <>
                    <p>{slotNoticeText(notice.kind, notice.alternatives.length > 0)}</p>
                    {notice.alternatives.map((alternative) => (
                        <button
                            key={alternative.start}
                            type="button"
                            onClick={() => onAlternative({ start: alternative.start, end: alternative.end })}
                            class="h-11 rounded-xl border-2 border-line bg-surface px-3 text-left font-semibold"
                        >
                            {formatSlot(alternative.start, alternative.end)}
                        </button>
                    ))}
                    <button type="button" onClick={onBack} class="self-start font-bold text-accent underline">
                        {uk.notices.pickOtherTime}
                    </button>
                </>
            )}

            {notice.kind === 'contact_master' && (
                <>
                    <p>{uk.notices.contactMaster}</p>
                    <ContactLinks contacts={notice.contacts} platform={platform} />
                </>
            )}

            {notice.kind === 'consent_outdated' && (
                <>
                    <p>{uk.notices.consentOutdated}</p>
                    <button type="button" onClick={() => window.location.reload()} class="self-start font-bold text-accent underline">
                        {uk.notices.reload}
                    </button>
                </>
            )}
        </div>
    );
}

function slotNoticeText(kind: 'slot_taken' | 'slot_not_offered', hasAlternatives: boolean): string {
    if (kind === 'slot_taken') {
        return hasAlternatives ? uk.notices.slotTaken : uk.notices.slotTakenNoAlternatives;
    }

    return hasAlternatives ? uk.notices.slotNotOffered : uk.notices.slotNotOfferedNoAlternatives;
}

function ContactLinks({ contacts, platform }: { contacts: MasterContacts | null; platform: Platform }) {
    if (contacts === null || (contacts.phone === null && contacts.instagram === null && contacts.viber === null)) {
        return null;
    }

    return (
        <ul class="flex flex-col gap-1">
            {contacts.phone !== null && (
                <li>
                    {uk.notices.contactPhone}:{' '}
                    <a class="font-bold text-accent underline" href={`tel:${contacts.phone}`}>
                        {contacts.phone}
                    </a>
                </li>
            )}
            {contacts.instagram !== null && (
                <li>
                    {uk.notices.contactInstagram}:{' '}
                    <a class="font-bold text-accent underline" href={safeLink(contacts.instagram.url)} target="_blank" rel="noopener noreferrer" onClick={(e) => openExternal(e, platform)}>
                        @{contacts.instagram.username}
                    </a>
                </li>
            )}
            {contacts.viber !== null && (
                <li>
                    <a class="font-bold text-accent underline" href={safeLink(contacts.viber.url)} rel="noopener noreferrer" onClick={(e) => openExternal(e, platform)}>
                        {uk.notices.contactViber}
                    </a>
                </li>
            )}
        </ul>
    );
}

/** Сторонні посилання — через Platform.openExternal (арх. 11.2): у Mini App вебвʼю не має йти на чужий сайт. */
function openExternal(event: MouseEvent, platform: Platform): void {
    const href = event.currentTarget instanceof HTMLAnchorElement ? event.currentTarget.href : '';

    if (href !== '' && platform.openExternal(href)) {
        event.preventDefault();
    }
}

/** Посилання з даних майстра — лише https:// або viber:// (javascript: тощо в href не потрапляє). */
function safeLink(url: string): string | undefined {
    return /^(https|viber):\/\//i.test(url) ? url : undefined;
}

