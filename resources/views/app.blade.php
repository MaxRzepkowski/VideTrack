<!DOCTYPE html>
<html lang="{{ \App\Support\Locales::declaredLanguage(app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#0a0a0d">

        <link rel="icon" href="/favicon.ico" sizes="48x48">
        <link rel="icon" href="/favicon.svg" sizes="any" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon-180x180.png">
        <link rel="manifest" href="/manifest.webmanifest">

        <title data-inertia>{{ config('app.name', 'Laravel') }}</title>

        {{-- Fetched beside the app's code; the app waits for it so its first paint already speaks the reader's language. --}}
        @php($fallback = \App\Support\Locales::fallback())
        <link rel="preload" href="{{ $page['props']['translations'] }}" as="fetch" crossorigin="anonymous"
            data-translations="{{ app()->getLocale() }}"
            @if (app()->getLocale() !== $fallback)
                data-fallback="{{ $fallback }}" data-fallback-url="{{ app(\App\Support\FrontTranslations::class)->url($fallback) }}"
            @endif
        >

        @routes(nonce: Vite::cspNonce())
        @vite(['resources/js/app.ts'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        <div hidden data-translation-error>
            <main class="flex min-h-dvh flex-col items-center justify-center gap-6 px-6 text-center">
                <img src="/logo.svg" alt="{{ config('app.name') }}" width="162" height="27" loading="lazy">
                <p id="translation-error" role="alert" class="text-ink">{{ __('common.something_went_wrong_please_try_again') }}</p>
                <button type="button" aria-describedby="translation-error"
                    class="bg-brand text-on-accent hover:bg-brand/90 h-11 rounded-xl px-5 font-semibold aria-busy:cursor-progress aria-busy:opacity-50">
                    {{ __('app.reload_new_version') }}
                </button>
            </main>
        </div>
        @inertia
    </body>
</html>
