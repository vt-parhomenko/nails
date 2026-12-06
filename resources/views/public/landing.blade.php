{{--
    Лендінг майстра /{slug} (арх. 11.2, 11.7, задача 1.3.1): фіксовані блоки — обкладинка з аватаром і ім'ям, опис,
    послуги з цінами, портфоліо з лайтбоксом, контакти — і липка кнопка «Записатися». JS лише один — inline-скрипт
    лайтбоксу на нативному <dialog>; без JS фото портфоліо відкривається звичайним посиланням. HTML кешується на edge
    (арх. 11.3): нічого персонального й живого тут немає. Кольори — лише токени resources/css/public.css, акцент
    майстра — перевизначення --accent* нижче (Tenants\Support\AccentColor).

    Дані — App\Modules\Tenants\Support\LandingPageView::build().
--}}
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $canonical }}">
    @unless ($indexable)
        <meta name="robots" content="noindex">
    @endunless
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:locale" content="uk_UA">
    @if ($ogImage !== null)
        <meta property="og:image" content="{{ $ogImage }}">
        <meta name="twitter:card" content="summary_large_image">
    @endif
    <meta name="theme-color" content="{{ $themeColor }}">
    @vite('resources/css/public.css')
    <style>{!! $accentCss !!}</style>
    <script type="application/ld+json">{!! $jsonLd !!}</script>
</head>
<body class="bg-page font-sans text-ink antialiased">
    <div class="mx-auto flex min-h-dvh w-full max-w-md flex-col">
        <header class="flex flex-col">
            @if ($hero !== null)
                <img
                    src="{{ $hero['src'] }}"
                    srcset="{{ $hero['srcset'] }}"
                    sizes="(max-width: 448px) 100vw, 448px"
                    width="{{ $hero['width'] }}"
                    height="{{ $hero['height'] }}"
                    alt="{{ $hero['alt'] }}"
                    fetchpriority="high"
                    class="aspect-video w-full object-cover"
                >
            @else
                <div class="h-24 w-full bg-accent-soft"></div>
            @endif

            <div class="flex flex-col gap-1 px-5 {{ $avatar !== null ? '-mt-10' : 'pt-5' }}">
                @if ($avatar !== null)
                    <img
                        src="{{ $avatar['src'] }}"
                        srcset="{{ $avatar['srcset'] }}"
                        sizes="80px"
                        width="80"
                        height="80"
                        alt="{{ $avatar['alt'] }}"
                        class="mb-2 size-20 rounded-full border-4 border-surface bg-surface object-cover"
                    >
                @endif
                <h1 class="text-2xl font-extrabold leading-tight">{{ $name }}</h1>
                @if ($headline !== null)
                    <p class="text-base text-muted">{{ $headline }}</p>
                @endif
                @if ($city !== null)
                    <p class="text-sm text-muted">{{ $city }}</p>
                @endif
            </div>
        </header>

        <main class="flex flex-1 flex-col gap-6 px-5 pt-5 pb-8">
            @if ($about !== [])
                <section class="flex flex-col gap-2" aria-labelledby="about-heading">
                    <h2 id="about-heading" class="text-lg font-bold">{{ $aboutHeading }}</h2>
                    @foreach ($about as $paragraph)
                        <p class="whitespace-pre-line text-base leading-relaxed">{{ $paragraph }}</p>
                    @endforeach
                </section>
            @endif

            @if ($services !== [])
                <section class="flex flex-col gap-3" aria-labelledby="services-heading">
                    <h2 id="services-heading" class="text-lg font-bold">{{ __('landing_page.services') }}</h2>
                    <ul class="flex flex-col gap-2">
                        @foreach ($services as $service)
                            <li>
                                <a href="{{ $service['url'] }}" class="flex items-center justify-between gap-3 rounded-2xl border border-line bg-surface px-4 py-3" aria-label="{{ __('landing_page.book_service', ['service' => $service['name']]) }}">
                                    <span class="flex min-w-0 flex-col">
                                        <span class="text-base font-bold">{{ $service['name'] }}</span>
                                        <span class="text-sm text-muted">{{ $service['duration'] }}</span>
                                    </span>
                                    <span class="shrink-0 text-base font-bold">{{ $service['price'] }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($portfolio !== [])
                <section class="flex flex-col gap-3" aria-labelledby="portfolio-heading">
                    <h2 id="portfolio-heading" class="text-lg font-bold">{{ __('landing_page.portfolio') }}</h2>
                    <ul class="grid grid-cols-3 gap-1">
                        @foreach ($portfolio as $photo)
                            <li>
                                <a href="{{ $photo['full'] }}" data-lightbox data-caption="{{ $photo['caption'] }}" data-alt="{{ $photo['alt'] }}" class="block">
                                    <img
                                        src="{{ $photo['src'] }}"
                                        srcset="{{ $photo['srcset'] }}"
                                        sizes="(max-width: 448px) 33vw, 150px"
                                        width="{{ $photo['width'] }}"
                                        height="{{ $photo['height'] }}"
                                        alt="{{ $photo['alt'] }}"
                                        loading="lazy"
                                        decoding="async"
                                        class="aspect-square w-full rounded-lg object-cover"
                                    >
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($contacts !== [])
                <section class="flex flex-col gap-3" aria-labelledby="contacts-heading">
                    <h2 id="contacts-heading" class="text-lg font-bold">{{ __('landing_page.contacts') }}</h2>
                    <ul class="flex flex-col gap-3 rounded-2xl border border-line bg-surface p-4 text-base">
                        @foreach ($contacts as $contact)
                            <li class="flex flex-col gap-0.5">
                                <span class="text-sm text-muted">{{ $contact['label'] }}</span>
                                @if ($contact['href'] !== null)
                                    <a href="{{ $contact['href'] }}" class="font-bold text-accent underline" @if ($contact['external']) rel="noopener noreferrer" target="_blank" @endif>{{ $contact['text'] }}</a>
                                @else
                                    <span class="font-bold">{{ $contact['text'] }}</span>
                                @endif
                                @if ($contact['note'] !== null)
                                    <span class="text-sm text-muted">{{ $contact['note'] }}</span>
                                @endif
                                @if ($contact['map'] !== null)
                                    <a href="{{ $contact['map'] }}" class="text-sm font-bold text-accent underline" rel="noopener noreferrer" target="_blank">{{ __('landing_page.map_link') }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </main>

        <div class="sticky bottom-0 flex flex-col border-t border-line bg-surface px-5 pt-3 pb-safe">
            <a href="{{ $bookUrl }}" class="flex h-13 items-center justify-center rounded-2xl bg-accent text-base font-bold text-on-accent">{{ __('landing_page.book') }}</a>
        </div>
    </div>

    @if ($portfolio !== [])
        {{-- Лайтбокс портфоліо: нативний <dialog>, закривається без JS (form method="dialog"). --}}
        <dialog id="lightbox" aria-label="{{ __('landing_page.portfolio') }}" class="m-auto max-h-dvh w-full max-w-md bg-ink p-0 text-surface backdrop:bg-ink/80">
            <figure class="flex flex-col items-center gap-2">
                <img alt="" class="max-h-dvh w-full object-contain">
                <figcaption class="px-5 text-sm empty:hidden"></figcaption>
            </figure>
            <div class="flex items-center justify-between gap-3 px-5 py-3">
                @if (count($portfolio) > 1)
                    <button type="button" data-prev aria-label="{{ __('landing_page.lightbox_prev') }}" class="h-11 rounded-xl bg-surface px-4 text-sm font-bold text-ink">{{ __('landing_page.lightbox_prev_short') }}</button>
                @endif
                <form method="dialog">
                    <button type="submit" class="h-11 rounded-xl bg-surface px-4 text-sm font-bold text-ink">{{ __('landing_page.lightbox_close') }}</button>
                </form>
                @if (count($portfolio) > 1)
                    <button type="button" data-next aria-label="{{ __('landing_page.lightbox_next') }}" class="h-11 rounded-xl bg-surface px-4 text-sm font-bold text-ink">{{ __('landing_page.lightbox_next_short') }}</button>
                @endif
            </div>
        </dialog>
        <script>
            (() => {
                const dialog = document.getElementById('lightbox');
                if (!(dialog instanceof HTMLDialogElement) || typeof dialog.showModal !== 'function') return;
                const links = Array.from(document.querySelectorAll('a[data-lightbox]'));
                const image = dialog.querySelector('img');
                const caption = dialog.querySelector('figcaption');
                let current = 0;
                const show = (index) => {
                    current = (index + links.length) % links.length;
                    const link = links[current];
                    image.src = link.href;
                    image.alt = link.dataset.alt || '';
                    caption.textContent = link.dataset.caption || '';
                };
                links.forEach((link, index) => link.addEventListener('click', (event) => {
                    event.preventDefault();
                    show(index);
                    dialog.showModal();
                }));
                dialog.querySelector('[data-prev]')?.addEventListener('click', () => show(current - 1));
                dialog.querySelector('[data-next]')?.addEventListener('click', () => show(current + 1));
                dialog.addEventListener('keydown', (event) => {
                    if (event.key === 'ArrowLeft') show(current - 1);
                    if (event.key === 'ArrowRight') show(current + 1);
                });
                dialog.addEventListener('click', (event) => {
                    if (event.target === dialog) dialog.close();
                });
            })();
        </script>
    @endif
</body>
</html>
