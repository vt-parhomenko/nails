// Точка входу острівця керування записом (арх. 11.5, задача 1.3.3). Blade-сторінка /b/{code} віддає шапку й
// bootstrap-JSON із самим записом; острівець замінює вміст #manage: деталі, «Змінити час» і «Скасувати». Середовище —
// через шар Platform, як на сторінці запису.
import './jitless';
import { render } from 'preact';
import { Header } from './components/Header';
import { todayIn } from './dates';
import { ukManage } from './lang/uk-manage';
import { readManageBootstrap } from './manage/bootstrap';
import { ManageApp } from './manage/ManageApp';
import { createPlatform } from './platform';

const root = document.getElementById('manage');

if (root !== null) {
    const boot = readManageBootstrap(document);
    root.replaceChildren();
    render(
        boot === null ? (
            <>
                <Header tenantName="" title={ukManage.title} />
                <p role="alert" class="px-5 py-4 text-sm">
                    {ukManage.failed}
                </p>
            </>
        ) : (
            <ManageApp boot={boot} platform={createPlatform(window)} today={todayIn(boot.appointment.timezone)} pageUrl={window.location.href} />
        ),
        root,
    );
}
