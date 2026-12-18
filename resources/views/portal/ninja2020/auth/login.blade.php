@extends('portal.ninja2020.layout.clean')
@section('meta_title', ctrans('texts.login'))

@section('head')

@component('portal.ninja2020.components.test')
<input type="hidden" id="test_email" value="{{ config('ninja.testvars.username') }}">
<input type="hidden" id="test_password" value="{{ config('ninja.testvars.password') }}">
@endcomponent

@endsection

@section('body')
    <div class="mm-cyber-login-grid">
        <div class="hidden lg:flex mm-cyber-hero">
            <div class="relative z-10">
                <div class="mm-cyber-tag">
                    <span class="mm-cyber-tag-dot"></span>
                    <span>MIKEL MEDIA // BILLING NODE</span>
                </div>
                <div class="mt-10">
                    <img src="{{ asset('images/mikel-media/logo-dark.svg') }}"
                         class="h-24 w-auto"
                         alt="Mikel Media"
                         id="hero_brand_logo">
                </div>
            </div>

            <div class="relative z-10 max-w-md space-y-4">
                <h2 class="text-3xl font-extrabold leading-tight text-white">
                    Facturación, propuestas y pagos en un solo terminal.
                </h2>
                <p class="text-sm leading-relaxed" style="color: var(--mm-text-muted);">
                    Accede de forma segura a tus facturas activas, historial de pagos, cotizaciones y documentos de proyecto con Mikel Media.
                </p>
                <div class="flex items-center gap-6 pt-4 text-xs" style="font-family: var(--mm-font-mono); color: var(--mm-teal-bright);">
                    <span>● TLS ENCRYPTED</span>
                    <span>◆ INSTANT PDF</span>
                    <span>▸ CLIENT PORTAL</span>
                </div>
            </div>

            <div class="relative z-10 text-xs" style="font-family: var(--mm-font-mono); color: var(--mm-text-dim);">
                SYS://MIKEL.MEDIA &nbsp;|&nbsp; &copy; {{ date('Y') }} MIKEL MEDIA
            </div>
        </div>

        <div class="min-h-screen flex items-center justify-center px-6 py-12">
            <div class="w-full max-w-md mm-cyber-panel">
                <div class="flex flex-col items-center mb-6 pb-5 border-b" style="border-color: var(--mm-border);">
                    @if(isset($company) && !is_null($company) && $company->present()->logo())
                        <img src="{{ $company->present()->logo() }}"
                             class="h-14 w-auto" alt="{{ $company->present()->name() }} logo" id="company_logo">
                    @else
                        <img src="{{ asset('images/mikel-media/logo-dark.svg') }}"
                             class="h-14 w-auto" alt="Mikel Media logo" id="company_logo">
                    @endif
                    <span class="mt-3 text-xs uppercase tracking-widest" style="font-family: var(--mm-font-mono); color: var(--mm-teal-bright);">
                        {{ ctrans('texts.client_portal') }}
                    </span>
                </div>

                <div class="flex flex-col">
                    <h1 class="text-2xl font-bold text-center text-white">{{ trans('texts.login') }}</h1>
                    <form action="{{ route('client.login') }}" method="post" class="mt-6">
                        @csrf
                        <div class="flex flex-col">
                            <label for="email" class="input-label">{{ ctrans('texts.email_address') }}</label>
                            <input type="email" name="email" id="email" class="input" value="{{ old('email') }}" autofocus>
                            @error('email')
                            <div class="validation validation-fail">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="flex flex-col mt-5">
                            <div class="flex justify-between items-center">
                                <label for="password" class="input-label">{{ ctrans('texts.password') }}</label>
                                <a class="text-xs button-link" href="{{ route('client.password.request') }}">{{ trans('texts.forgot_password') }}</a>
                            </div>
                            @if(isset($company) && !is_null($company))
                            <input type="hidden" name="company_key" value="{{$company->company_key}}">
                            @endif
                            <input type="password" name="password" id="password" class="input">
                            @error('password')
                            <div class="validation validation-fail">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="mt-6">
                            <button id="loginBtn" class="button button-primary button-block">{{ trans('texts.login') }}</button>
                        </div>
                    </form>

                    @if(!is_null($company) && $company->client_can_register)
                        <div class="mt-5 text-center">
                            <a class="button-link text-sm" href="{{ route('client.register') }}">{{ ctrans('texts.register_label') }}</a>
                        </div>
                    @endif

                    @if(!is_null($company) && !empty($company->present()->website()))
                        <div class="mt-4 text-center">
                            <a class="button-link text-sm" href="{{ $company->present()->website() }}">
                                {{ ctrans('texts.back_to', ['url' => parse_url($company->present()->website())['host'] ?? $company->present()->website() ]) }}
                            </a>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
