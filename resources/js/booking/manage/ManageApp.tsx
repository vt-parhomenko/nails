import { useEffect, useState } from 'preact/hooks';
import { Header } from '../components/Header';
import { ukManage } from '../lang/uk-manage';
import type { Platform } from '../platform';
import type { ManagedAppointment } from './api';
import type { ManageBootstrap } from './bootstrap';
import { DetailsView, type Notice } from './DetailsView';
import { RescheduleView } from './RescheduleView';

type Props = {
    boot: ManageBootstrap;
    platform: Platform;
    /** Сьогодні в часовому поясі тенанта (YYYY-MM-DD). */
    today: string;
    /** Адреса цієї сторінки (посилання в події календаря). */
    pageUrl: string;
};

/** Керування записом за посиланням (арх. 11.5): деталі → «Змінити час» (календар і вікна) → деталі з результатом. */
export function ManageApp({ boot, platform, today, pageUrl }: Props) {
    const [appointment, setAppointment] = useState<ManagedAppointment>(boot.appointment);
    const [view, setView] = useState<'details' | 'reschedule'>('details');
    const [notice, setNotice] = useState<Notice | null>(null);

    // «Назад» з вибору нового часу — кнопка в шапці й системна «Назад» (WebPlatform: запис в історії браузера).
    useEffect(() => {
        platform.setBack(view === 'reschedule' ? () => setView('details') : null);
    }, [platform, view]);

    useEffect(() => {
        window.scrollTo(0, 0);
    }, [view]);

    useEffect(() => {
        platform.ready();
    }, [platform]);

    function changed(updated: ManagedAppointment, message: string): void {
        setAppointment(updated);
        setNotice({ kind: 'success', text: message });
        setView('details');
    }

    return (
        <>
            <Header
                tenantName={appointment.tenant.name}
                title={view === 'reschedule' ? ukManage.rescheduleTitle : ukManage.title}
                onBack={view === 'reschedule' && !platform.hasNativeControls ? () => setView('details') : undefined}
            />

            {view === 'reschedule' ? (
                <RescheduleView
                    appointment={appointment}
                    apiUrl={boot.api_url}
                    platform={platform}
                    today={today}
                    horizonDays={boot.rules.horizon_days}
                    onRescheduled={(updated) => changed(updated, updated.status === 'pending' ? ukManage.rescheduledPending : ukManage.rescheduledNow)}
                />
            ) : (
                <DetailsView
                    appointment={appointment}
                    apiUrl={boot.api_url}
                    platform={platform}
                    pageUrl={pageUrl}
                    notice={notice}
                    onNotice={setNotice}
                    onCancelled={(updated) => changed(updated, ukManage.cancelledNow)}
                    onReschedule={() => {
                        setNotice(null);
                        setView('reschedule');
                    }}
                />
            )}
        </>
    );
}
