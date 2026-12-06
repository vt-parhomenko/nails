{{--
    Сторінка запису /{slug}/book (арх. 11.2–11.4, задача 1.1.7). Острівець Preact (resources/js/booking/main.tsx)
    читає bootstrap-JSON з #{{ $bootstrapId }} і замінює вміст #booking. HTML кешується на edge (арх. 11.3):
    нічого персонального й живого тут немає.

    @var string $tenantName
    @var string $description
    @var string $accentCss
    @var string $themeColor
    @var bool $bookable
    @var string $bootstrapId
    @var string|null $bootstrapJson
    @var string|null $consentHtml
    @var array{phone: ?string, phone_display: ?string, instagram_username: ?string, instagram_url: ?string, viber_url: ?string} $contacts
--}}
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ __('booking_page.title', ['name' => $tenantName]) }}</title>
    <meta name="description" content="{{ $description }}">
    <meta name="theme-color" content="{{ $themeColor }}">
    @vite('resources/css/public.css')
    {{-- Акцент майстра з опублікованого лендінгу (задача 1.3.1): значення збирає сервер, лише #rrggbb. --}}
    <style>{!! $accentCss !!}</style>
    @if ($bookable)
        @vite('resources/js/booking/main.tsx')
    @endif
</head>
<body class="bg-page font-sans text-ink antialiased">
    <div id="booking" class="mx-auto flex min-h-dvh w-full max-w-md flex-col">
        {{-- Та сама шапка, що й в острівці: до старту JS сторінка вже має заголовок. --}}
        <header class="flex h-15 shrink-0 items-center px-5">
            <div class="flex min-w-0 flex-col">
                <h1 class="text-lg font-bold leading-tight">{{ __('booking_page.heading') }}</h1>
                <span class="truncate text-xs text-muted">{{ $tenantName }}</span>
            </div>
        </header>

        @if ($bookable)
            <p class="px-5 py-2 text-sm text-muted">{{ __('booking_page.loading') }}</p>
            <noscript>
                <p class="px-5 py-2 text-sm">{{ __('booking_page.noscript') }}</p>
            </noscript>
        @else
            <main class="flex flex-col gap-4 px-5 py-4">
                <div class="flex flex-col gap-2 rounded-2xl border border-line bg-surface p-4">
                    <h2 class="text-lg font-bold">{{ __('booking_page.unavailable_title') }}</h2>
                    <p class="text-sm text-muted">{{ __('booking_page.unavailable_text') }}</p>
                    @if ($contacts['phone'] !== null || $contacts['instagram_url'] !== null || $contacts['viber_url'] !== null)
                        <ul class="flex flex-col gap-1 pt-2 text-sm">
                            @if ($contacts['phone'] !== null)
                                <li>{{ __('booking_page.contact_phone') }}: <a class="font-bold text-accent underline" href="tel:{{ $contacts['phone'] }}">{{ $contacts['phone_display'] }}</a></li>
                            @endif
                            @if ($contacts['instagram_url'] !== null)
                                <li>{{ __('booking_page.contact_instagram') }}: <a class="font-bold text-accent underline" href="{{ $contacts['instagram_url'] }}" rel="noopener noreferrer" target="_blank">{{ '@'.$contacts['instagram_username'] }}</a></li>
                            @endif
                            @if ($contacts['viber_url'] !== null)
                                <li><a class="font-bold text-accent underline" href="{{ $contacts['viber_url'] }}" rel="noopener noreferrer">{{ __('booking_page.contact_viber') }}</a></li>
                            @endif
                        </ul>
                    @endif
                </div>
            </main>
        @endif
    </div>

    @if ($bookable)
        <script type="application/json" id="{{ $bootstrapId }}">{!! $bootstrapJson !!}</script>

        {{-- Текст згоди (відкриває посилання біля чекбокса). Закривається без JS: form method="dialog". --}}
        <dialog id="consent-text" aria-labelledby="consent-text-title" class="m-auto w-full max-w-md rounded-2xl bg-surface p-0 text-ink backdrop:bg-ink/40">
            <div class="flex flex-col gap-4 p-5">
                <div class="flex items-start justify-between gap-3">
                    <h2 id="consent-text-title" class="text-lg font-bold leading-tight">{{ __('booking_page.consent_title') }}</h2>
                    <form method="dialog">
                        <button type="submit" class="h-9 rounded-xl px-2 text-sm font-bold text-accent">{{ __('booking_page.consent_close') }}</button>
                    </form>
                </div>
                <div class="legal-text">{!! $consentHtml !!}</div>
            </div>
        </dialog>
    @endif
</body>
</html>
