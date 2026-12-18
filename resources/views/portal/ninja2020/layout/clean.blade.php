<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

    <head>
        <script>
            window.gtag = window.gtag || function () {};
            window.trackEvent = window.trackEvent || function () {};
        </script>

        <!-- Title -->
        @if(isset($account) && !$account->isPaid())
            <title>@yield('meta_title', '') — {{ config('ninja.app_name', 'Mikel Media Billing') }}</title>
        @elseif(auth()->guard('contact')->check())
            <title>@yield('meta_title', '') — {{ auth()->guard('contact')->user()->client->getSetting('name') }}</title>
        @elseif(isset($company) && !is_null($company))
            <title>@yield('meta_title', '') — {{ $company->present()->name() }}</title>
        @else
            <title>@yield('meta_title', '')</title>
        @endif

        @yield('head')
        
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="@yield('meta_description')"/>

        <!-- CSRF Token -->
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <!-- Scripts -->
        @vite('resources/js/app.js')

        <!-- Fonts -->
        <style>
            @font-face {
              font-family: 'Open Sans';
              font-style: normal;
              font-weight: 400;
              font-stretch: 100%;
              font-display: swap;
              src: url( {{asset('css/memSYaGs126MiZpBA-UvWbX2vVnXBbObj2OVZyOOSr4dVJWUgsjZ0B4gaVI.woff2')}}) format('woff2');
              unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+2000-206F, U+2074, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD;
            }
        </style>

        <!-- Styles -->
        @include('portal.ninja2020.components.primary-color')
        @vite('resources/sass/app.scss')
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600&family=Poppins:wght@600;700;800&family=Source+Sans+3:wght@400;600&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="{{ asset('css/mikel-cyberpunk.css') }}">
        <link href="{{ asset('images/mikel-media/favicon.svg') }}" rel="icon" type="image/svg+xml">
        <meta name="theme-color" content="#080F1D">

        <link rel="canonical" href="{{ config('ninja.app_url') }}/{{ request()->path() }}"/>

        {{-- Feel free to push anything to header using @push('header') --}}
        @stack('head')

        @livewireStyles

        @if((bool) \App\Utils\Ninja::isSelfHost() && isset($company))
            <style>
                {!! $company->settings->portal_custom_css !!}
            </style>
        @endif
    </head>

    <body data-portal="client" class="antialiased mm-cyberpunk {{ $custom_body_class ?? '' }}">
        @if(session()->has('message'))
            <div class="py-1 text-sm text-center text-white bg-primary disposable-alert">
                {{ session('message') }}
            </div>
        @endif

        <div class="px-4 pt-4">
            @include('portal.ninja2020.components.analytics-consent', ['cleanLayout' => true])
        </div>
        @yield('body')

        @livewireScriptConfig
        <script>
            document.addEventListener('livewire:init', () => {
                Livewire.on('update-csrf', ({ token }) => {
                    document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
                    document.querySelector('[data-csrf]')?.setAttribute('data-csrf', token);
                });
            });
        </script>

    </body>

    <footer>
        @yield('footer')
        @stack('footer')
    </footer>

</html>
