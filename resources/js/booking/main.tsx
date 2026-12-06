// Точка входу острівця запису (арх. 11.2, задача 1.1.7). Blade-сторінка /{slug}/book віддає шапку й bootstrap-JSON;
// острівець замінює вміст #booking повним потоком запису.
import { render } from 'preact';
import { App } from './App';
import { readBootstrap, type Bootstrap } from './bootstrap';
import { Header } from './components/Header';
import { todayIn } from './dates';
import { uk } from './lang/uk';

const root = document.getElementById('booking');

if (root !== null) {
    const boot = readBootstrap(document);
    root.replaceChildren();
    render(boot === null ? <BootFailed /> : <App {...initialProps(boot, new URLSearchParams(window.location.search))} />, root);
}

function initialProps(boot: Bootstrap, query: URLSearchParams) {
    const requested = query.get('s');

    return {
        boot,
        today: todayIn(boot.tenant.timezone),
        initialServiceId: boot.services.find((s) => s.id === requested)?.id ?? boot.services[0]?.id ?? '',
        src: query.get('src'),
    };
}

function BootFailed() {
    return (
        <>
            <Header tenantName="" />
            <p role="alert" class="px-5 py-4 text-sm">
                {uk.boot.failed}
            </p>
        </>
    );
}
