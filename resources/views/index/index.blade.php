<!DOCTYPE html>
<html data-report-errors="{{ $report_errors }}" data-rc="{{ $rc }}" data-user-agent="{{ $user_agent }}" data-login="{{ $login }}" data-signup="{{ $signup }}" data-white-label="{{ $white_label }}" data-microsoft-client-id="{{ config('services.microsoft.client_id') }}">
<head>
    <!-- Source: https://github.com/invoiceninja/invoiceninja -->
    <!-- Version: {{ config('ninja.app_version') }} -->
  <meta charset="UTF-8">
  <title>{{ $white_label ? "" : config('ninja.app_name')  }}</title>
  <link href="{{ asset('images/mikel-media/favicon.svg') }}" rel="icon" type="image/svg+xml">
  <meta name="theme-color" content="#080F1D">
  <meta name="google-signin-client_id" content="{{ config('services.google.client_id') }}">
  <link rel="manifest" href="manifest.json?v={{ config('ninja.app_version') }}">
  <script src="{{ asset('js/pdf.min.js') }}"></script>

  @if(config('services.microsoft.client_id'))
    <!-- Microsoft OAuth library -->
    <script type="text/javascript" 
      src="https://alcdn.msauth.net/browser/2.14.2/js/msal-browser.min.js"
      integrity="sha384-ggh+EF1aSqm+Y4yvv2n17KpurNcZTeYUZUvhPziElsstmIEubyEB6AIVpKLuZgr"
      crossorigin="anonymous">
    </script>
  @endif
  
  @if(\App\Utils\Ninja::isHosted())

  <!-- Apple OAuth Library -->
  <script type="text/javascript" src="https://appleid.cdn-apple.com/appleauth/static/jsapi/appleid/1/en_US/appleid.auth.js"></script>


  <!-- G Tag Manager -->
  <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
  new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
  j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
  'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
  })(window,document,'script','dataLayer','GTM-WMJ5W23');</script>
  <!-- End G Tag Manager -->

  @endif
  <script type="text/javascript">
    pdfjsLib.GlobalWorkerOptions.workerSrc = "{{ asset('js/pdf.worker.min.js') }}";
  </script>
   <script>
    window.flutterConfiguration = {
      @if(!\App\Utils\Ninja::isHosted())
        canvasKitBaseUrl: "{{ $canvas_path }}/canvaskit/"
      @endif
    };
  </script>
</head>
<body style="background-color:#080F1D; margin:0; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;">

  @if(\App\Utils\Ninja::isHosted())
    <!-- Google Tag Manager (noscript) -->
    <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-WMJ5W23"
    height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
    <!-- End Google Tag Manager (noscript) -->
  @endif

  <style>
    .mm-boot-splash {
      position: fixed; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 20px;
      background-color: #080F1D;
      background-image:
        radial-gradient(circle at 20% 20%, rgba(125, 70, 140, 0.28), transparent 45%),
        radial-gradient(circle at 80% 80%, rgba(78, 191, 191, 0.18), transparent 45%),
        linear-gradient(rgba(78, 191, 191, 0.05) 1px, transparent 1px),
        linear-gradient(90deg, rgba(78, 191, 191, 0.05) 1px, transparent 1px);
      background-size: 100% 100%, 100% 100%, 32px 32px, 32px 32px;
    }
    .mm-boot-splash::before { content: ''; position: fixed; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, #7D468C 0%, #4EBFBF 55%, #F2785C 100%); }
    .mm-boot-logo { height: 68px; width: auto; filter: drop-shadow(0 0 18px rgba(78, 191, 191, 0.25)); }
    .mm-boot-bar { width: 220px; height: 3px; background: rgba(78, 191, 191, 0.18); overflow: hidden; position: relative; }
    .mm-boot-bar::after { content: ''; position: absolute; inset: 0; width: 45%; background: linear-gradient(90deg, #7D468C, #4EBFBF, #F2785C); animation: mmBootSlide 1.3s ease-in-out infinite; }
    .mm-boot-label { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; letter-spacing: 0.18em; text-transform: uppercase; color: #76DDDD; }
    @keyframes mmBootSlide { 0% { transform: translateX(-100%); } 100% { transform: translateX(320%); } }
    @media (prefers-reduced-motion: reduce) { .mm-boot-bar::after { animation: none; width: 100%; } }
  </style>

  <script>
    @if (request()->clear_local)
      window.onload = function() {
        window.localStorage.clear();
      }
    @endif
    
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', function () {
        navigator.serviceWorker.register('flutter_service_worker.js?v={{ config('ninja.app_version') }}');
      });
    }

    document.addEventListener('DOMContentLoaded', function(event) {
      document.getElementById('loader').style.display = 'none';
    });

    
    function invokeServiceWorkerUpdateFlow() {
      // you have a better UI here, reloading is not a great user experince here.
      const confirmed = alert('New version of the app is available. Refresh now');
      if (confirmed == true) {
        window.location.reload();
      }
    }
    async function handleServiceWorker() {
      if ('serviceWorker' in navigator) {
        // get the ServiceWorkerRegistration instance
        const registration = await navigator.serviceWorker.getRegistration();
        // (it is also returned from navigator.serviceWorker.register() function)

        if (registration) {
          // detect Service Worker update available and wait for it to become installed
          registration.addEventListener('updatefound', () => {
            if (registration.installing) {
              // wait until the new Service worker is actually installed (ready to take over)
              registration.installing.addEventListener('statechange', () => {
                if (registration.waiting) {
                  // if there's an existing controller (previous Service Worker), show the prompt
                  if (navigator.serviceWorker.controller) {
                    invokeServiceWorkerUpdateFlow(registration);
                  } else {
                    // otherwise it's the first install, nothing to do
                    console.log('Service Worker initialized for the first time');
                  }
                }
              });
            }
          });

          let refreshing = false;

          // detect controller change and refresh the page
          navigator.serviceWorker.addEventListener('controllerchange', () => {
            if (!refreshing) {
              window.location.reload();
              refreshing = true;
            }
          });
        }
      }
    }

    handleServiceWorker();
  
  </script>

  <script defer src="{{ $path }}?v={{ config('ninja.app_version') }}" type="application/javascript"></script>

  <div class="mm-boot-splash" id="loader">
    <img src="{{ asset('images/mikel-media/logo-dark.svg') }}" alt="Mikel Media" class="mm-boot-logo">
    <div class="mm-boot-bar"></div>
    <div class="mm-boot-label">MIKEL MEDIA // BILLING CORE</div>
  </div>

</body>
</html>