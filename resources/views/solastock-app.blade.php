<!DOCTYPE html>
@php
    $allowedLocales = ['en', 'ar', 'fr', 'ru', 'ur', 'de', 'es', 'zh', 'pt', 'tr', 'it'];
    $locale = session('solastock_locale', app()->getLocale());
    if (! in_array($locale, $allowedLocales, true)) {
        $locale = 'en';
    }
    app()->setLocale($locale);
    $dir = in_array($locale, ['ar', 'ur'], true) ? 'rtl' : 'ltr';
    $selectedTranslations = in_array($locale, ['en','ar'], true) ? null : json_decode(file_get_contents(resource_path('js/solastock/i18n/locales/'.$locale.'.json')), true, 512, JSON_THROW_ON_ERROR);
@endphp
<html lang="{{ $locale }}" dir="{{ $dir }}">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>SolaInv — {{ __('inventory.app_title') }}</title>

    <link rel="icon" href="{{ asset('imgs/favicon-solastock.svg') }}" type="image/svg+xml">

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Arabic:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700&display=swap" rel="stylesheet" />
    {{-- Font Awesome (sidebar/nav icons, matching the SolaCount app) --}}
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha512-DTOQO9RWCH3ppGqcWaEA1BIZOC6xxalwEsw9c2QQeAIftl+Vegovlnee1c9QX4TctnWMn13TZye+giMm8e2LwA==" crossorigin="anonymous" referrerpolicy="no-referrer" />

    {{-- No-flash theme boot (same key the React theme store uses). --}}
    <script>{!! file_get_contents(resource_path('js/solavel-display-preferences.js')) !!}</script>
    <script>
        (function () {
            var t = window.solavelApplyDisplayPreferences(@json(session('solavel_display_preferences', [])), @json(session('display_preferences_user_id')), 'solastock_theme');
            if (!t) t = (window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches) ? "dark" : "light";
            try { localStorage.setItem("solastock_theme", t); } catch (_) {}
            document.documentElement.setAttribute("data-theme", t);
            window.SOLASTOCK_LOCALE = @json(['locale' => $locale, 'dir' => $dir]);
            window.SOLASTOCK_TRANSLATIONS = @json($selectedTranslations);
            window.SOLASTOCK_FEATURES = @json(['cashHandoff' => (bool) config('integration_safety.financial_origin_cash_handoff_enabled', false)]);
            window.SOLASTOCK_BASE_PATH = @json(app()->environment('staging') ? '' : '/inventory');
        })();
    </script>

    {{-- Vite React app (no CDN React, no in-browser Babel, no window.DB). --}}
    @viteReactRefresh
    @vite(['resources/js/solastock/styles/solastock.css', 'resources/js/solastock/app.jsx'])
    <script>{!! file_get_contents(resource_path('js/solavel-language-default.js')) !!}</script>
</head>
<body>
    <div id="solastock-root"></div>
@if(isset($memberManagement))
<script id="member-management-context" type="application/json">@json($memberManagement)</script>
@endif
@include('solabot-host')
</body>
</html>
