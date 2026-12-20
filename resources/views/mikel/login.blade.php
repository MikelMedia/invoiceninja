<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mikel Media // Hub Access</title>
    <link rel="icon" href="{{ asset('images/mikel-media/favicon.svg') }}" type="image/svg+xml">
    <meta name="theme-color" content="#080F1D">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600&family=Poppins:wght@600;700;800&family=Source+Sans+3:wght@400;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/mikel-cyberpunk.css') }}">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        .mm-login-wrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; }
        .mm-login-box { width: 100%; max-width: 420px; }
        .mm-field { margin-bottom: 16px; }
        .mm-field label { display: block; margin-bottom: 6px; }
        .mm-field input { width: 100%; padding: 11px 14px; font-size: 14px; }
        .mm-btn { width: 100%; padding: 12px 18px; cursor: pointer; font-size: 13px; border: none; }
        .mm-err { padding: 10px 14px; margin-bottom: 16px; font-family: var(--mm-font-mono); font-size: 12px; }
    </style>
</head>
<body class="mm-cyberpunk">
    <div class="mm-login-wrap">
        <div class="mm-cyber-panel mm-login-box">
            <div style="display:flex;flex-direction:column;align-items:center;margin-bottom:22px;padding-bottom:18px;border-bottom:1px solid var(--mm-border);">
                <img src="{{ asset('images/mikel-media/logo-dark.svg') }}" alt="Mikel Media" style="height:48px;margin-bottom:12px;">
                <div class="mm-cyber-tag"><span class="mm-cyber-tag-dot"></span>MIKEL HUB // IA ACCESS</div>
                <p style="font-size:13px;color:var(--mm-text-muted);margin-top:10px;text-align:center;">
                    Inicia sesión con tu mismo correo y clave de administrador de Invoice Ninja.
                </p>
            </div>

            @if($errors->any())
                <div class="mm-err alert-failure">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('mikel.login.submit') }}">
                @csrf
                <div class="mm-field">
                    <label for="email">Correo Administrador</label>
                    <input id="email" type="email" name="email" value="{{ old('email', 'mikel@mikel.media') }}" required autofocus>
                </div>
                <div class="mm-field">
                    <label for="password">Contraseña</label>
                    <input id="password" type="password" name="password" required>
                </div>
                <button type="submit" class="mm-btn button-primary">⚡ Entrar a Mikel Hub</button>
            </form>

            <div style="margin-top:16px;text-align:center;">
                <a href="{{ url('/') }}" class="button-link" style="font-family:var(--mm-font-mono);font-size:12px;text-decoration:none;">← Volver al Admin</a>
            </div>
        </div>
    </div>
</body>
</html>
