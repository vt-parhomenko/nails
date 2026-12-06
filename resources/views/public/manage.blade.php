{{--
    Керування записом за посиланням /b/{code} (арх. 11.5, задача 1.3.3). Острівець Preact (resources/js/booking/manage.tsx)
    читає bootstrap-JSON з #{{ $bootstrapId }} і замінює вміст #manage. Сторінка персональна: не кешується, не
    індексується й не передає свою адресу (з кодом) у Referer — заголовки ставить secret.url, тут дублюють meta.

    @var string $tenantName
    @var string $accentCss
    @var string $themeColor
    @var string $bootstrapId
    @var string $bootstrapJson
--}}
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('manage_page.title', ['name' => $tenantName]) }}</title>
    <meta name="theme-color" content="{{ $themeColor }}">
    @vite('resources/css/public.css')
    {{-- Акцент майстра з опублікованого лендінгу (задача 1.3.1): значення збирає сервер, лише #rrggbb. --}}
    <style>{!! $accentCss !!}</style>
    @vite('resources/js/booking/manage.tsx')
</head>
<body class="bg-page font-sans text-ink antialiased">
    <div id="manage" class="mx-auto flex min-h-dvh w-full max-w-md flex-col">
        {{-- Та сама шапка, що й в острівці: до старту JS сторінка вже має заголовок. --}}
        <header class="flex h-15 shrink-0 items-center px-5">
            <div class="flex min-w-0 flex-col">
                <h1 class="text-lg font-bold leading-tight">{{ __('manage_page.heading') }}</h1>
                <span class="truncate text-xs text-muted">{{ $tenantName }}</span>
            </div>
        </header>

        <p class="px-5 py-2 text-sm text-muted">{{ __('manage_page.loading') }}</p>
        <noscript>
            <p class="px-5 py-2 text-sm">{{ __('manage_page.noscript') }}</p>
        </noscript>
    </div>

    <script type="application/json" id="{{ $bootstrapId }}">{!! $bootstrapJson !!}</script>
</body>
</html>
