import type { MasterContacts } from '../api';
import { uk } from '../lang/uk';
import type { Platform } from '../platform';

/** Публічні контакти майстра: «Зв'яжіться з майстром» (contact_master, сторінка керування записом). */
export function ContactLinks({ contacts, platform }: { contacts: MasterContacts | null; platform: Platform }) {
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

