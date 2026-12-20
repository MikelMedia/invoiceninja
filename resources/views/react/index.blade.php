<!DOCTYPE html>
<html lang="en" class="h-full dark">
  <head>
    <title>{{ config('ninja.app_name', 'Mikel Media Billing') }}</title>

    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="theme-color" content="#080F1D" />
    <meta name="description" content="Mikel Media Billing — Proposals, Invoices, Payment Plans &amp; Split Billing." />

    <script>
      document.documentElement.style.backgroundColor = '#080F1D';
      try {
        // Default React admin theme preference to dark mode if not explicitly chosen yet
        if (!localStorage.getItem('theme')) {
          localStorage.setItem('theme', 'dark');
        }
      } catch (e) {}
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;600&family=Poppins:wght@600;700;800&family=Source+Sans+3:wght@400;600&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="/rsms/inter.css" />

    <link rel="icon" href="/images/mikel-media/favicon.svg" type="image/svg+xml" />
    <link rel="apple-touch-icon" href="/logo180.png" />
    <link rel="manifest" href="/manifest.json" />
    <script type="module" crossorigin src="/bundle.BKmn6OsD.js"></script>
    <link rel="modulepreload" crossorigin href="/rolldown-runtime-CNC7AqOf.js">
    <link rel="modulepreload" crossorigin href="/react-Augu_vA3.js">
    <link rel="modulepreload" crossorigin href="/jsx-runtime-CTknu7_t.js">
    <link rel="modulepreload" crossorigin href="/dayjs.min-B20a2GVr.js">
    <link rel="modulepreload" crossorigin href="/route-U8GxvC4E.js">
    <link rel="modulepreload" crossorigin href="/colors-TfpS0wk2.js">
    <link rel="modulepreload" crossorigin href="/mutation-BC16V_mC.js">
    <link rel="modulepreload" crossorigin href="/dist-B0uS0W1R.js">
    <link rel="modulepreload" crossorigin href="/forms-y56RWEdO.js">
    <link rel="modulepreload" crossorigin href="/LanguageSelector-DopHymzC.js">
    <link rel="modulepreload" crossorigin href="/active-element-history-C8hxnPYB.js">
    <link rel="modulepreload" crossorigin href="/Modal-Cxf3bs3_.js">
    <link rel="modulepreload" crossorigin href="/PasswordConfirmation-CSw7gYCU.js">
    <link rel="modulepreload" crossorigin href="/useHasPermission-FJDxuXxG.js">
    <link rel="modulepreload" crossorigin href="/useCurrentSettingsLevel-ONNl_lxI.js">
    <link rel="modulepreload" crossorigin href="/useInvoiceEditor-CyMFcmKp.js">
    <link rel="modulepreload" crossorigin href="/company-users-CKp2A9z4.js">
    <link rel="modulepreload" crossorigin href="/user-DPy_TKxD.js">
    <link rel="modulepreload" crossorigin href="/store-Cne4lApr.js">
    <link rel="modulepreload" crossorigin href="/useLogo-CYcOiaX9.js">
    <link rel="modulepreload" crossorigin href="/preload-helper-Czpn1I53.js">
    <link rel="modulepreload" crossorigin href="/useClickAway-CjSTRsLQ.js">
    <link rel="modulepreload" crossorigin href="/cards-BVx_10AH.js">
    <link rel="modulepreload" crossorigin href="/useDebounce-n27W-x2R.js">
    <link rel="modulepreload" crossorigin href="/Check-BohSRkVM.js">
    <link rel="modulepreload" crossorigin href="/Plus-DnBF1UIP.js">
    <link rel="modulepreload" crossorigin href="/Combobox-DFqhxiQp.js">
    <link rel="modulepreload" crossorigin href="/usePreferences-BTj6mdtt.js">
    <link rel="modulepreload" crossorigin href="/useCurrencies-DRe0Doj8.js">
    <link rel="modulepreload" crossorigin href="/CurrencySelector-CUUesy-0.js">
    <link rel="modulepreload" crossorigin href="/payment-terms-DvMA7t4T.js">
    <link rel="modulepreload" crossorigin href="/data-table-9-JA5grQ.js">
    <link rel="modulepreload" crossorigin href="/clients-CemOtuwt.js">
    <link rel="modulepreload" crossorigin href="/useCountries-BW5J9kP1.js">
    <link rel="modulepreload" crossorigin href="/CountrySelector-BBiN82Ho.js">
    <link rel="modulepreload" crossorigin href="/NumberInputField-B37vpa5W.js">
    <link rel="modulepreload" crossorigin href="/group-settings-CJHalnjv.js">
    <link rel="modulepreload" crossorigin href="/TabGroup-CqfWYeeB.js">
    <link rel="modulepreload" crossorigin href="/ClientCreate-DeIFuLNG.js">
    <link rel="modulepreload" crossorigin href="/useTitle-ChMsCCbd.js">
    <link rel="modulepreload" crossorigin href="/invoiceninja-logo@dark-Vey_CsTT.js">
    <link rel="modulepreload" crossorigin href="/index.esm-BLgLXHpi.js">
    <link rel="modulepreload" crossorigin href="/formik.esm-B8X12sop.js">
    <link rel="modulepreload" crossorigin href="/dist-Dg3gyr1N.js">
    <link rel="modulepreload" crossorigin href="/docuninja-BjHsM0Rg.js">
    <link rel="modulepreload" crossorigin href="/logo-image-Ci-lQaFi.js">
    <link rel="modulepreload" crossorigin href="/dateRange-DQIlr_0r.js">
    <link rel="modulepreload" crossorigin href="/useInjectCompanyChanges-KjdBBhQa.js">
    <link rel="modulepreload" crossorigin href="/useHandleCurrentCompanyChange-BMG9cZCh.js">
    <link rel="modulepreload" crossorigin href="/CloudUpload--x0nZbi0.js">
    <link rel="modulepreload" crossorigin href="/settings-BjHsM0Rg.js">
    <link rel="modulepreload" crossorigin href="/Trash-B6digZTq.js">
    <link rel="modulepreload" crossorigin href="/src-CEFbjvQU.js">
    <link rel="stylesheet" crossorigin href="/src-CEtBEZOg.css">
    <link rel="stylesheet" href="/css/mikel-react-cyberpunk.css?v=2">
  </head>

  <body class="h-full">
    <noscript>You need to enable JavaScript to run this app.</noscript>
    <div id="root"></div>
    <a href="/mikel" class="mm-hub-fab" title="Abrir Mikel Media AI & Billing Control Center">
      <span class="mm-hub-fab-dot"></span>
      <span>MIKEL HUB // IA</span>
    </a>
  </body>
</html>
