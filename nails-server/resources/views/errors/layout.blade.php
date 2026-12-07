{{--
    Спільна розмітка сторінок помилок (404, 429, 4xx, 503, 5xx) замість стандартних англійських сторінок Laravel:
    тексти — resources/lang/uk/errors.php, кольори й шрифт — токени public.css. Нічого з запиту на сторінці немає, вона
    не індексується; inline-коду немає (CSP групи public ставиться лише на відповіді < 400, але й з нею сторінка працює).
    Без зібраного фронтенду (CI-образ) — без стилів, а не 500: сторінка помилки не має падати сама.

    @var string $title
    @var string $text
--}}
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }}</title>
    @if (is_file(public_path('build/manifest.json')) || app(\Illuminate\Foundation\Vite::class)->isRunningHot())
        @vite('resources/css/public.css')
    @endif
</head>
<body class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto flex min-h-dvh w-full max-w-md flex-col gap-4 px-5 py-4">
        <div class="flex flex-col gap-2 rounded-2xl border border-line bg-surface p-4">
            <h1 class="text-lg font-bold">{{ $title }}</h1>
            <p class="text-sm text-muted">{{ $text }}</p>
        </div>
    </main>
</body>
</html>
