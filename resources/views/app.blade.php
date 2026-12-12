<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    {{-- Zelta-only landing: brand is fixed to Zelta on zelta.app and on finaegis.org/app. --}}
    {{--
        Copy rules: plain full sentences, one thought per sentence, no slogans and
        no SDK or provider names in visible text (never "passkey"). Claim only what
        the app does today; switched-off features (subscription, rewards, shop
        payments by QR code, privacy shielding, AI agents) are not offered here.
        Regulatory wording (Z1 non-custodial statement, Z4 Zelta Trust disclaimer)
        stays word for word; see docs/REGULATORY-CLAIMS.md.
    --}}
    @php
        $brand = 'Zelta';
        $isFinAegisSite = app()->environment('demo') || config('brand.show_promo_pages');

        $pageTitle = 'Stablecoin wallet without a seed phrase | ' . $brand;
        $pageDescription = $brand . ' is a self-custody wallet for USDC and USDT. You sign in with your email and Face ID or your fingerprint, with no seed phrase. Get the free test app.';

        // Regulatory copy kit, word for word (docs/REGULATORY-CLAIMS.md).
        $z1 = 'Zelta is non-custodial wallet software. Zelta and its operator are not a bank, electronic money institution, payment institution or crypto-asset service provider, and do not hold, exchange or transmit users\' funds. Any card or off-ramp services will be provided by licensed third parties under their own terms.';
        $z4 = 'Zelta Trust levels and on-chain attestations are in-app features. They are not a regulated identity-verification or KYC service, not an eIDAS electronic identification or trust service, and are not intended to satisfy any third party\'s legal KYC or AML obligations.';

        // The visible FAQ and the FAQPage JSON-LD are both built from this array.
        $faqs = [
            ['q' => 'What is ' . $brand . '?', 'a' => $brand . ' is a self-custody wallet app for the stablecoins USDC and USDT. You sign in with a code sent to your email and then with Face ID or your fingerprint. There is no seed phrase and no password.'],
            ['q' => 'Does ' . $brand . ' hold my money?', 'a' => 'No. ' . $brand . ' is non-custodial, so only you hold the keys to your wallet. ' . $brand . ' never holds your money. Every payment needs your approval with Face ID or your fingerprint.'],
            ['q' => 'Is ' . $brand . ' a bank?', 'a' => 'No. ' . $z1],
            ['q' => 'Which coins and networks can I use?', 'a' => 'You can hold USDC and USDT. You can send and receive them on Polygon, Base, Arbitrum and Solana. Please use only these four networks with ' . $brand . '.'],
            ['q' => 'How do I buy crypto?', 'a' => 'You can buy crypto in the app with a bank transfer or a card. Third-party providers handle the purchase under their own terms. The offers you see depend on your country.'],
            ['q' => 'Is there a ' . $brand . ' card?', 'a' => 'A virtual card is being tested with a small group of people. It is not open to everyone.'],
            ['q' => 'What are Zelta Trust levels?', 'a' => 'Zelta Trust levels are an optional part of the app. They show how much of your identity you have chosen to confirm. ' . $z4],
            ['q' => 'Can I delete my account?', 'a' => 'Yes. You can delete your account from the Profile tab in the app.'],
        ];

        $navLinks = [
            'Why ' . $brand => '#problem',
            'What you can do' => '#features',
            'Security' => '#security',
            'How to start' => '#start',
            'Questions' => '#faq',
        ];

        $testFlightUrl = 'https://testflight.apple.com/join/uVmKx4UH';
        $androidUtm = 'utm_source=zelta_landing&utm_medium=cta&utm_campaign=android_open_test';
        $androidOptInUrl = 'https://play.google.com/apps/testing/com.zelta.wallet?' . $androidUtm;
        $androidInstallUrl = 'https://play.google.com/store/apps/details?id=com.zelta.wallet&' . $androidUtm;
    @endphp

    <title>{{ $pageTitle }}</title>

    @include('partials.favicon')

    @include('partials.seo', [
        'title' => $brand . ' is a stablecoin wallet without a seed phrase',
        'description' => $pageDescription,
        'keywords' => 'stablecoin wallet, USDC wallet, USDT wallet, self-custody wallet, non-custodial wallet, wallet without seed phrase, crypto wallet app, ' . $brand,
        'canonical' => url('/'),
    ])

    {{-- Fonts: Space Grotesk, JetBrains Mono, DM Sans --}}
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=space-grotesk:400,500,600,700&dm-sans:400,500,600,700&jetbrains-mono:400,500,700&display=swap" rel="stylesheet" />

    {{-- Pre-compiled Tailwind CSS — standalone, no Vite dependency --}}
    {{-- Rebuild: npx tailwindcss -c tailwind.landing.config.js -i resources/css/landing.css -o public/css/app-landing.css --minify --}}
    <link rel="stylesheet" href="/css/app-landing.css">

    @if(config('brand.ga_id'))
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ config('brand.ga_id') }}"></script>
    <script>
      window.dataLayer = window.dataLayer || [];
      function gtag(){dataLayer.push(arguments);}
      gtag('js', new Date());
      gtag('config', '{{ config('brand.ga_id') }}');
    </script>
    @endif

    <style>
        /* ── Base ── */
        html { scroll-behavior: smooth; }
        body {
            background: #fff;
            color: #0a0a0a;
            font-family: 'Space Grotesk', system-ui, sans-serif;
            overflow-x: hidden;
        }
        ::selection { background: #ccff00; color: #000; }

        /* ── Missing Tailwind utilities (not in pre-compiled app-landing.css) ── */
        .bg-z-purple { background-color: #c8a8f0; }
        @media (min-width: 640px) {
            .sm\:grid-cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (min-width: 768px) {
            .md\:grid-cols-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
            .md\:text-4xl { font-size: 2.25rem; line-height: 2.5rem; }
            .md\:py-20 { padding-top: 5rem; padding-bottom: 5rem; }
        }
        @media (min-width: 1024px) {
            .lg\:grid-cols-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        }
        .py-16 { padding-top: 4rem; padding-bottom: 4rem; }
        .grid-cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .gap-10 { gap: 2.5rem; }
        .m-0 { margin: 0; }
        [id] { scroll-margin-top: 6rem; }

        /* ── Brutalist utilities ── */
        .bru-border { border: 3px solid #0a0a0a; }
        .bru-card { border: 3px solid #0a0a0a; box-shadow: 6px 6px 0px #0a0a0a; }
        .bru-card-sm { border: 3px solid #0a0a0a; box-shadow: 3px 3px 0px #0a0a0a; }
        .bru-card-lg { border: 3px solid #0a0a0a; box-shadow: 8px 8px 0px #0a0a0a; }
        .hs-4 { box-shadow: 4px 4px 0px #0a0a0a; }

        /* ── Section headings and cards ── */
        .z-h2 { font-family: 'Space Grotesk', system-ui, sans-serif; font-weight: 900; letter-spacing: -0.04em; line-height: 1; font-size: clamp(2.25rem, 5vw, 3rem); margin: 0 0 1rem; }
        .z-lead { font-family: 'DM Sans', system-ui, sans-serif; font-size: 1.125rem; color: #444; max-width: 40rem; margin: 0 0 2.5rem; }
        .z-card { background: #fff; border: 3px solid #0a0a0a; box-shadow: 6px 6px 0 #0a0a0a; border-radius: 2rem; padding: 1.75rem; display: flex; flex-direction: column; }
        .z-card-icon { width: 56px; height: 56px; border-radius: 9999px; overflow: hidden; border: 3px solid #0a0a0a; box-shadow: 3px 3px 0 #0a0a0a; margin-bottom: 1.25rem; flex-shrink: 0; background: #fff; }
        .z-card-icon img { width: 100%; height: 100%; display: block; }
        .z-card h3 { font-family: 'Space Grotesk', system-ui, sans-serif; font-weight: 900; letter-spacing: -0.03em; line-height: 1.15; font-size: 1.375rem; margin: 0 0 0.5rem; }
        .z-card p { font-family: 'DM Sans', system-ui, sans-serif; font-size: 1rem; color: #444; margin: 0; }
        .z-card p + p { margin-top: 0.5rem; }

        /* ── Security list ── */
        .z-points { list-style: none; margin: 0; padding: 0; display: grid; gap: 1rem; }
        .z-point { display: flex; align-items: center; gap: 1rem; background: #fff; border: 3px solid #0a0a0a; box-shadow: 4px 4px 0 #0a0a0a; border-radius: 1.25rem; padding: 1rem 1.25rem; }
        .z-point img { width: 48px; height: 48px; border-radius: 0.75rem; border: 3px solid #0a0a0a; flex-shrink: 0; }
        .z-point p { margin: 0; font-family: 'DM Sans', system-ui, sans-serif; font-size: 1.05rem; font-weight: 500; }

        /* ── Steps ── */
        .z-step-num { display: inline-flex; width: 3rem; height: 3rem; align-items: center; justify-content: center; border: 3px solid #0a0a0a; border-radius: 0.875rem; font-family: 'Space Grotesk', system-ui, sans-serif; font-weight: 900; font-size: 1.5rem; margin-bottom: 1rem; box-shadow: 3px 3px 0 #0a0a0a; }

        /* ── Animations ── */
        @keyframes fade-in-up {
            from { opacity: 0; transform: translateY(30px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @keyframes fade-in-left {
            from { opacity: 0; transform: translateX(-40px); }
            to { opacity: 1; transform: translateX(0); }
        }
        @keyframes fade-in-right {
            from { opacity: 0; transform: translateY(30px) rotate(0deg); }
            to { opacity: 1; transform: translateY(0) rotate(3deg); }
        }
        @keyframes pop-in {
            from { opacity: 0; transform: scale(0); }
            to { opacity: 1; transform: scale(1); }
        }

        .anim-fade-in-left { animation: fade-in-left 0.7s ease-out both; }
        .anim-fade-in-right { animation: fade-in-right 0.8s ease-out 0.2s both; }
        .anim-fade-in-up { animation: fade-in-up 0.6s ease-out both; }

        /* ── Scrollbar ── */
        ::-webkit-scrollbar { width: 6px; }
        ::-webkit-scrollbar-track { background: #f5f5f5; }
        ::-webkit-scrollbar-thumb { background: rgba(0,0,0,0.15); border-radius: 3px; }
        ::-webkit-scrollbar-thumb:hover { background: rgba(0,0,0,0.25); }

        /* ── Skip to content ── */
        .skip-to-content {
            position: absolute; top: -100%; left: 50%;
            transform: translateX(-50%);
            padding: 8px 16px; background: #ccff00; color: #000;
            font-weight: 600; border-radius: 0 0 8px 8px; z-index: 100;
            transition: top 0.2s;
        }
        .skip-to-content:focus { top: 0; }

        /* ── FAQ accordion ── */
        .faq-answer { max-height: 0; overflow: hidden; transition: max-height 0.3s ease, opacity 0.3s ease; opacity: 0; }
        .faq-answer.open { max-height: 1000px; opacity: 1; }
        .faq-toggle { transition: transform 0.25s ease; }
        .faq-toggle.open { transform: rotate(45deg); }

        /* ── Button hover + focus ── */
        .btn-hover { transition: transform 0.15s ease; }
        .btn-hover:hover { transform: scale(1.06); }
        .btn-hover:active { transform: scale(0.95); }
        .btn-hover:focus-visible { outline: 3px solid #7000ff; outline-offset: 2px; }

        /* ── Focus visible for interactive elements ── */
        button:focus-visible, a:focus-visible { outline: 3px solid #7000ff; outline-offset: 2px; }

        /* ── Mobile menu ── */
        .mobile-menu { display: none; animation: fade-in-up 0.2s ease-out; }
        .mobile-menu.open { display: flex; }

        /* ── Phone scrollbar hide ── */
        .phone-scroll::-webkit-scrollbar { display: none; }
        .phone-scroll { scrollbar-width: none; }

        /* ── Sticker animations ── */
        .sticker { animation: pop-in 0.5s cubic-bezier(0.34, 1.56, 0.64, 1) both; }
        .sticker-0 { animation-delay: 0.4s; }
        .sticker-1 { animation-delay: 0.6s; }
        .sticker-2 { animation-delay: 0.5s; }
        .sticker-3 { animation-delay: 0.7s; }

        /* ── Reduced motion ── */
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: 0.01ms !important;
            }
            html { scroll-behavior: auto; }
        }
    </style>

    {{-- JSON-LD structured data: Organization, WebSite, MobileApplication. The FAQPage block sits with the FAQ below. --}}
    <x-schema type="organization" />
    <x-schema type="website" />
    <x-schema type="software" />
</head>
<body class="antialiased">

    <a href="#main-content" class="skip-to-content">Skip to content</a>

    {{-- ═══════════════════════════════════════════════════════════════
         NAVIGATION
    ═══════════════════════════════════════════════════════════════ --}}
    <nav class="fixed top-4 left-1/2 z-50 w-[95%] max-w-5xl -translate-x-1/2" aria-label="Main navigation">
        <div class="flex items-center justify-between rounded-full px-4 py-2.5 md:px-6 bru-border hs-4"
             style="background: rgba(255,255,255,0.92); backdrop-filter: blur(12px);">

            {{-- Logo --}}
            <a href="{{ url('/') }}" class="flex items-center gap-2" aria-label="{{ $brand }} home">
                <div class="flex h-9 w-9 items-center justify-center rounded-lg text-lg font-black font-heading tracking-tighter bg-mint bru-border">
                    Z
                </div>
                <span class="text-xl font-bold hidden sm:inline font-heading tracking-tighter">{{ $brand }}</span>
            </a>

            {{-- Desktop links --}}
            <div class="hidden md:flex items-center gap-6">
                @foreach($navLinks as $label => $href)
                <a href="{{ $href }}" class="text-sm font-medium text-text-sec hover:underline decoration-2 underline-offset-4">{{ $label }}</a>
                @endforeach
            </div>

            {{-- Right CTA --}}
            <div class="flex items-center gap-3">
                <a href="#get-the-app" class="btn-hover rounded-full px-5 py-2 text-sm font-bold bg-acid bru-border text-obsidian">
                    Get the app
                </a>

                {{-- Hamburger (mobile) --}}
                <button id="mobile-toggle" class="md:hidden flex flex-col gap-1.5 p-1" aria-label="Toggle navigation menu" aria-expanded="false" aria-controls="mobile-menu">
                    <span class="block h-0.5 w-5 rounded-full bg-obsidian transition-all"></span>
                    <span class="block h-0.5 w-5 rounded-full bg-obsidian transition-all"></span>
                    <span class="block h-0.5 w-5 rounded-full bg-obsidian transition-all"></span>
                </button>
            </div>
        </div>

        {{-- Mobile dropdown --}}
        <div id="mobile-menu" class="mobile-menu mt-2 flex-col gap-2 rounded-3xl p-5 md:hidden bru-border hs-4"
             style="background: rgba(255,255,255,0.95); backdrop-filter: blur(12px);" aria-hidden="true">
            @foreach($navLinks as $label => $href)
            <a href="{{ $href }}" class="text-base font-medium py-1 mobile-link">{{ $label }}</a>
            @endforeach
        </div>
    </nav>


    <main id="main-content">

    {{-- ═══════════════════════════════════════════════════════════════
         HERO — what Zelta is, for whom, one call to action
    ═══════════════════════════════════════════════════════════════ --}}
    <section class="relative pt-28 pb-16 md:pt-36 md:pb-24 px-5"
             style="background: linear-gradient(150deg, #a8f0c4 0%, #c0f5d6 40%, #c8a8f0 100%);">
        <div class="mx-auto max-w-7xl grid grid-cols-1 md:grid-cols-2 gap-12 items-center">

            {{-- Left text --}}
            <div class="anim-fade-in-left">
                <h1 class="text-5xl sm:text-6xl lg:text-7xl font-black leading-[0.95] font-heading tracking-tighter">
                    A stablecoin wallet <span class="text-z-purple">without a seed phrase</span>
                </h1>

                <p class="mt-6 text-lg md:text-xl max-w-lg font-medium font-body text-text-sec">
                    {{ $brand }} is a wallet app for people who want to hold USDC and USDT themselves.
                    You sign in with your email and Face ID or your fingerprint.
                    Only you hold the keys, and {{ $brand }} never holds your money.
                </p>

                <div class="mt-8 flex flex-wrap items-center gap-4">
                    <a href="#get-the-app"
                       class="btn-hover rounded-full px-8 py-3.5 text-base font-bold bru-card bg-acid text-obsidian">
                        Get the test app &rarr;
                    </a>
                </div>
                <p class="mt-4 text-sm font-medium font-body text-text-sec">
                    The test versions for iPhone and Android are free.
                </p>
            </div>

            {{-- Right — phone mockup. aria-hidden because the hero copy already says what the app does; the mockup is decorative. --}}
            <div class="relative flex justify-center anim-fade-in-right" aria-hidden="true">

                {{-- Floating stickers (desktop only) --}}
                @php
                $stickers = [
                    ['svg' => '/icons/lock.svg', 'pos' => 'top: -2%; left: -2%;', 'rotate' => '-12deg'],
                    ['svg' => '/icons/qr-code.svg', 'pos' => 'top: 5%; right: -5%;', 'rotate' => '8deg'],
                    ['svg' => '/icons/fingerprint.svg', 'pos' => 'bottom: 18%; left: -5%;', 'rotate' => '-6deg'],
                    ['svg' => '/icons/checkmark.svg', 'pos' => 'bottom: 2%; right: -2%;', 'rotate' => '15deg'],
                ];
                @endphp
                @foreach($stickers as $i => $s)
                <div class="absolute z-10 hidden md:block sticker sticker-{{ $i }}" style="{{ $s['pos'] }} transform: rotate({{ $s['rotate'] }});">
                    <div class="rounded-2xl overflow-hidden bru-card" style="width: 64px; height: 64px;">
                        <img src="{{ $s['svg'] }}" alt="" class="h-full w-full">
                    </div>
                </div>
                @endforeach

                {{-- Phone frame --}}
                <div class="relative w-[280px] md:w-[375px] overflow-hidden bru-card-lg"
                     style="border-width: 6px; border-radius: 2.5rem; background: linear-gradient(180deg, #a8f0c4 0%, #c0f5d6 40%, #c8a8f0 100%); aspect-ratio: 9 / 19.5;">
                    <div class="flex h-full flex-col">

                        {{-- Dynamic island --}}
                        <div class="flex justify-center pt-3">
                            <div class="h-[24px] w-[90px] rounded-full bg-black"></div>
                        </div>

                        {{-- Status bar --}}
                        <div class="flex items-center justify-between px-6 py-1.5">
                            <span class="text-[11px] font-medium font-mono">9:41</span>
                            <div class="flex items-center gap-1.5">
                                <div class="flex items-end gap-[2px]">
                                    @foreach([6, 8, 10, 12] as $h)
                                    <div style="width: 3px; height: {{ $h }}px; border-radius: 1px; background: #0a0a0a; opacity: 0.4;"></div>
                                    @endforeach
                                </div>
                                <div style="width: 22px; height: 10px; border-radius: 3px; border: 1.5px solid rgba(0,0,0,0.4); position: relative; margin-left: 2px;">
                                    <div style="position: absolute; top: 2px; left: 2px; width: 14px; height: 4px; border-radius: 1px; background: rgba(0,0,0,0.4);"></div>
                                    <div style="position: absolute; right: -3px; top: 2.5px; width: 2px; height: 4px; border-radius: 0 1px 1px 0; background: rgba(0,0,0,0.4);"></div>
                                </div>
                            </div>
                        </div>

                        {{-- Scrollable app content --}}
                        <div class="flex-1 overflow-y-auto phone-scroll">
                            <div class="px-5 pb-4 flex flex-col gap-4">

                                {{-- Header bar --}}
                                <div class="flex items-center justify-between pt-1">
                                    <div class="flex items-center gap-1.5 rounded-full bg-white bru-border" style="padding: 6px 12px;">
                                        <div class="rounded-full bg-z-green" style="width: 8px; height: 8px;"></div>
                                        <span class="font-mono text-sm font-semibold">Solana</span>
                                    </div>

                                    <div class="flex items-center" style="gap: 12px;">
                                        {{-- Bell --}}
                                        <div class="relative">
                                            <div class="flex items-center justify-center rounded-full bg-white bru-border" style="width: 48px; height: 48px;">
                                                <img src="/icons/bell.svg" alt="" style="width: 30px; height: 30px;">
                                            </div>
                                            <div class="flex items-center justify-center rounded-full bg-z-red absolute" style="top: -2px; right: -4px; width: 18px; height: 18px;">
                                                <span class="text-[10px] font-bold text-white">2</span>
                                            </div>
                                        </div>

                                        {{-- Avatar --}}
                                        <div class="flex items-center justify-center rounded-full bru-card-sm"
                                             style="width: 48px; height: 48px; background: linear-gradient(135deg, #a8f0c4, #c8a8f0);">
                                            <span class="font-heading tracking-tighter text-lg font-bold text-white">A</span>
                                        </div>
                                    </div>
                                </div>

                                {{-- Balance card --}}
                                <div class="rounded-[20px] bru-card p-5" style="background: linear-gradient(135deg, #a8f0c4, #a8c8f0);">
                                    <div class="flex items-start justify-between">
                                        <div class="flex flex-col gap-1">
                                            <div class="flex items-center gap-2">
                                                <span class="font-body text-sm font-medium text-text-sec">Total balance</span>
                                                <div class="flex items-center rounded-full bg-mint bru-border" style="gap: 4px; padding: 3px 8px;">
                                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="#0a0a0a" xmlns="http://www.w3.org/2000/svg"><path d="M12 2L3 7v5c0 5.5 3.8 10.7 9 12 5.2-1.3 9-6.5 9-12V7l-9-5Z"/></svg>
                                                    <span class="font-mono text-[11px] font-bold">FACE ID</span>
                                                </div>
                                            </div>
                                            <div class="flex items-baseline gap-1">
                                                <span style="font-size: 36px; font-weight: 700; font-variant-numeric: tabular-nums; letter-spacing: -0.02em;">$1,248.35</span>
                                                <span class="font-mono text-sm font-bold text-text-sec">USDC</span>
                                            </div>
                                            <span class="font-mono text-sm text-text-muted">USDC on Solana</span>
                                        </div>
                                        <div class="flex items-center justify-center bg-bg-tertiary border border-border-subtle" style="width: 44px; height: 44px; border-radius: 10px;">
                                            <img src="/icons/qr-code.svg" alt="" style="width: 28px; height: 28px;">
                                        </div>
                                    </div>
                                    <div class="flex items-center gap-2 mt-4">
                                        <span class="font-mono text-[11px] text-text-muted">WALLET ID</span>
                                        <span class="font-mono text-sm text-text-sec">8xR9k&hellip;4f2Z</span>
                                        <div class="flex-1"></div>
                                        <span class="font-mono text-[11px] text-z-purple font-medium">Copy</span>
                                    </div>
                                </div>

                                {{-- Quick actions --}}
                                <div class="flex justify-center gap-4">
                                    @foreach([['svg' => '/icons/arrow-up-right.svg', 'label' => 'Send'], ['svg' => '/icons/arrow-down-left.svg', 'label' => 'Receive'], ['svg' => '/icons/qr-code.svg', 'label' => 'Scan']] as $action)
                                    <div class="flex flex-col items-center gap-2">
                                        <div class="flex items-center justify-center rounded-full overflow-hidden bru-card-sm" style="width: 56px; height: 56px;">
                                            <img src="{{ $action['svg'] }}" alt="" class="w-full h-full">
                                        </div>
                                        <span class="font-body text-sm font-medium text-text-sec">{{ $action['label'] }}</span>
                                    </div>
                                    @endforeach
                                </div>

                                {{-- Security status --}}
                                <div class="flex flex-col" style="gap: 12px;">
                                    <span class="font-heading tracking-tighter text-xl font-bold">Security</span>
                                    <div class="flex items-center flex-1 bg-white bru-card" style="gap: 12px; padding: 14px; border-radius: 14px;">
                                        <div class="overflow-hidden bru-border flex-shrink-0" style="width: 44px; height: 44px; border-radius: 10px;">
                                            <img src="/icons/fingerprint.svg" alt="" class="w-full h-full">
                                        </div>
                                        <div>
                                            <p class="font-body text-sm font-bold">Face ID is on</p>
                                            <p class="font-body text-[13px] text-text-muted">It approves every payment</p>
                                        </div>
                                    </div>
                                </div>

                                {{-- Recent activity --}}
                                <div class="flex flex-col" style="gap: 16px;">
                                    <div class="flex items-center justify-between">
                                        <span class="font-heading tracking-tighter text-xl font-bold">Recent activity</span>
                                        <span class="font-body text-sm font-medium text-z-purple">See all</span>
                                    </div>

                                    <div class="overflow-hidden bg-white bru-card" style="border-radius: 16px;">
                                        @php
                                        $transactions = [
                                            ['svg' => '/icons/arrow-up-right.svg', 'name' => 'Sent to Anna', 'date' => 'Today 3:41 PM', 'amount' => '-$42.50', 'pos' => false, 'network' => 'Solana'],
                                            ['svg' => '/icons/arrow-down-left.svg', 'name' => 'USDT received', 'date' => 'Yesterday 2:15 PM', 'amount' => '+$120.00', 'pos' => true, 'network' => 'Polygon'],
                                            ['svg' => '/icons/arrow-down-left.svg', 'name' => 'USDC received', 'date' => 'Yesterday 11:30 AM', 'amount' => '+$500.00', 'pos' => true, 'network' => 'Base'],
                                            ['svg' => '/icons/arrow-up-right.svg', 'name' => 'Sent to Tom', 'date' => 'Mar 5 9:20 AM', 'amount' => '-$12.00', 'pos' => false, 'network' => 'Arbitrum'],
                                        ];
                                        @endphp
                                        @foreach($transactions as $i => $tx)
                                        <div>
                                            <div class="flex items-center" style="padding: 12px 16px; gap: 14px;">
                                                <div class="rounded-full overflow-hidden border border-border-subtle flex-shrink-0" style="width: 44px; height: 44px;">
                                                    <img src="{{ $tx['svg'] }}" alt="" class="w-full h-full">
                                                </div>
                                                <div class="flex-1 min-w-0">
                                                    <p class="font-body text-[15px] font-medium leading-tight">{{ $tx['name'] }}</p>
                                                    <div class="flex items-center gap-1.5 mt-0.5">
                                                        <span class="font-body text-[13px] text-text-muted">{{ $tx['date'] }}</span>
                                                        <div class="rounded-full bg-z-green" style="width: 5px; height: 5px;"></div>
                                                        <span class="font-body text-[11px] text-z-green">Confirmed</span>
                                                    </div>
                                                </div>
                                                <div class="flex flex-col items-end flex-shrink-0 gap-0.5">
                                                    <span class="text-sm font-semibold {{ $tx['pos'] ? 'text-z-green' : 'text-obsidian' }}" style="font-variant-numeric: tabular-nums;">{{ $tx['amount'] }}</span>
                                                    <span class="font-mono text-[10px] text-text-muted">{{ $tx['network'] }}</span>
                                                </div>
                                            </div>
                                            @if($i < count($transactions) - 1)
                                            <div class="bg-border-subtle mx-4" style="height: 1px;"></div>
                                            @endif
                                        </div>
                                        @endforeach
                                    </div>
                                </div>

                            </div>
                        </div>

                        {{-- Bottom tab bar --}}
                        <div class="flex items-center justify-around bg-white" style="padding: 8px; border-top: 3px solid #0a0a0a;">
                            @php
                            $phoneTabs = [
                                ['svg' => '/icons/home.svg', 'label' => 'Home', 'active' => true],
                                ['svg' => 'wallet', 'label' => 'Wallet', 'active' => false],
                                ['svg' => null, 'label' => 'Pay', 'active' => false],
                                ['svg' => '/icons/clock.svg', 'label' => 'Activity', 'active' => false],
                                ['svg' => '/icons/user.svg', 'label' => 'Profile', 'active' => false],
                            ];
                            @endphp
                            @foreach($phoneTabs as $tab)
                                @if($tab['svg'])
                                <div class="flex flex-col items-center flex-1" style="gap: 4px; padding: 4px 0;">
                                    @if($tab['svg'] === 'wallet')
                                    {{-- No wallet icon in /icons, so a simple inline wallet shape --}}
                                    <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#0a0a0a" stroke-width="2.2" stroke-linejoin="round" style="opacity: {{ $tab['active'] ? '1' : '0.4' }};"><rect x="3" y="6" width="18" height="13" rx="3"/><path d="M3 9h14a2 2 0 0 1 2 2"/><circle cx="16.5" cy="13.5" r="1.3" fill="#0a0a0a"/></svg>
                                    @else
                                    <img src="{{ $tab['svg'] }}" alt="" style="width: 26px; height: 26px; opacity: {{ $tab['active'] ? '1' : '0.4' }};">
                                    @endif
                                    <span class="phone-tab-label font-mono text-[11px] {{ $tab['active'] ? 'text-obsidian' : 'text-text-muted' }}">{{ $tab['label'] }}</span>
                                </div>
                                @else
                                <div class="flex items-center justify-center rounded-full bg-acid bru-card-sm" style="width: 56px; height: 56px; margin-top: -16px;" data-tab="{{ $tab['label'] }}">
                                    <img src="/icons/qr-code.svg" alt="" style="width: 36px; height: 36px;">
                                </div>
                                @endif
                            @endforeach
                        </div>

                        {{-- Home indicator --}}
                        <div class="flex justify-center bg-white" style="padding: 6px 0;">
                            <div class="rounded-full bg-bg-tertiary" style="height: 4px; width: 96px;"></div>
                        </div>

                    </div>
                </div>
            </div>

        </div>

        {{-- Bottom border --}}
        <div class="absolute bottom-0 left-0 right-0 h-1 bg-obsidian"></div>
    </section>


    {{-- ═══════════════════════════════════════════════════════════════
         THE PROBLEM WE SOLVE
    ═══════════════════════════════════════════════════════════════ --}}
    @php
    $problems = [
        ['icon' => '/icons/fingerprint.svg', 'title' => 'Seed phrases are easy to lose', 'text' => 'Many wallets give you a list of secret words that you must never lose. In ' . $brand . ' you sign in with your email and Face ID or your fingerprint instead.'],
        ['icon' => '/icons/qr-code.svg', 'title' => 'Crypto apps feel too technical', 'text' => 'In ' . $brand . ' you send money by scanning your friend\'s QR code. You do not need to copy long addresses by hand.'],
        ['icon' => '/icons/shield-check.svg', 'title' => 'Someone else holds your coins', 'text' => 'When your coins stay on an exchange, the exchange holds them for you. In ' . $brand . ' only you hold the keys, and ' . $brand . ' never holds your money.'],
    ];
    @endphp
    <section id="problem" class="px-5 py-20 md:py-28 bg-white">
        <div class="mx-auto max-w-6xl">
            <h2 class="z-h2">The problem we solve</h2>
            <p class="z-lead">{{ $brand }} is made for people who want their own crypto wallet and find most wallets hard to use.</p>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                @foreach($problems as $card)
                <div class="z-card">
                    <div class="z-card-icon"><img src="{{ $card['icon'] }}" alt="" loading="lazy"></div>
                    <h3>{{ $card['title'] }}</h3>
                    <p>{{ $card['text'] }}</p>
                </div>
                @endforeach
            </div>
        </div>
    </section>


    {{-- ═══════════════════════════════════════════════════════════════
         WHAT YOU CAN DO
    ═══════════════════════════════════════════════════════════════ --}}
    @php
    $features = [
        ['icon' => '/icons/globe.svg', 'bg' => '#a8f0c4', 'title' => 'Hold USDC and USDT', 'text' => 'You keep both stablecoins in one wallet that only you control. ' . $brand . ' works on Polygon, Base, Arbitrum and Solana.'],
        ['icon' => '/icons/qr-code.svg', 'bg' => '#c8a8f0', 'title' => 'Send with a QR code', 'text' => 'You scan a friend\'s wallet QR code to send them money. You check the amount and approve it with Face ID or your fingerprint.'],
        ['icon' => '/icons/arrow-down-left.svg', 'bg' => '#a8c8f0', 'title' => 'Get paid', 'text' => 'You show your own QR code or share your wallet address. The payment then appears in your activity list.'],
        ['icon' => '/icons/credit-card.svg', 'bg' => '#f9a8d4', 'title' => 'Buy crypto', 'text' => 'You can buy crypto in the app with a bank transfer or a card. Third-party providers handle the purchase under their own terms.'],
    ];
    @endphp
    <section id="features" class="px-5 py-20 md:py-28 bg-bg-tertiary">
        <div class="mx-auto max-w-6xl">
            <h2 class="z-h2">What you can do with {{ $brand }}</h2>
            <p class="z-lead">{{ $brand }} lets you hold, send and receive stablecoins from your phone.</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
                @foreach($features as $card)
                <div class="z-card" style="background: {{ $card['bg'] }};">
                    <div class="z-card-icon"><img src="{{ $card['icon'] }}" alt="" loading="lazy"></div>
                    <h3>{{ $card['title'] }}</h3>
                    <p>{{ $card['text'] }}</p>
                </div>
                @endforeach
            </div>
        </div>
    </section>


    {{-- ═══════════════════════════════════════════════════════════════
         SECURITY
    ═══════════════════════════════════════════════════════════════ --}}
    @php
    $securityPoints = [
        ['icon' => '/icons/lock.svg', 'text' => $brand . ' is non-custodial. Only you hold the keys, and ' . $brand . ' never holds your money.'],
        ['icon' => '/icons/fingerprint.svg', 'text' => 'Every payment needs your Face ID or your fingerprint.'],
        ['icon' => '/icons/smartphone.svg', 'text' => 'The app locks itself when you leave it.'],
        ['icon' => '/icons/shield-check.svg', 'text' => 'You can see the devices connected to your account and remove any of them.'],
        ['icon' => '/icons/bell.svg', 'text' => 'A tap on a notification opens the screen it is about.'],
    ];
    @endphp
    <section id="security" class="px-5 py-20 md:py-28" style="background: linear-gradient(160deg, #c0f5d6 0%, #a8f0c4 100%);">
        <div class="mx-auto max-w-6xl grid grid-cols-1 md:grid-cols-2 gap-10 items-start">
            <div>
                <h2 class="z-h2">How security works</h2>
                <p class="z-lead" style="margin-bottom: 0;">{{ $brand }} asks for your approval before any money leaves your wallet. You stay in control of every payment.</p>
            </div>
            <ul class="z-points">
                @foreach($securityPoints as $point)
                <li class="z-point">
                    <img src="{{ $point['icon'] }}" alt="" loading="lazy">
                    <p>{{ $point['text'] }}</p>
                </li>
                @endforeach
            </ul>
        </div>
    </section>


    {{-- ═══════════════════════════════════════════════════════════════
         HOW TO START
    ═══════════════════════════════════════════════════════════════ --}}
    @php
    $steps = [
        ['bg' => 'bg-acid', 'title' => 'Install the app', 'text' => 'Install the test version on your iPhone or your Android phone.'],
        ['bg' => 'bg-lavender', 'title' => 'Sign in with your email', 'text' => 'Enter your email address and type the code that we send you.'],
        ['bg' => 'bg-mint', 'title' => 'Turn on Face ID or your fingerprint', 'text' => 'You use it to approve each payment. Your wallet is then ready.'],
    ];
    @endphp
    <section id="start" class="px-5 py-20 md:py-28 bg-white">
        <div class="mx-auto max-w-6xl">
            <h2 class="z-h2">How to start</h2>
            <p class="z-lead">You can set up {{ $brand }} in three steps.</p>
            <ol class="grid grid-cols-1 md:grid-cols-3 gap-6" style="list-style: none; margin: 0; padding: 0;">
                @foreach($steps as $i => $step)
                <li class="z-card">
                    <span class="z-step-num {{ $step['bg'] }}" aria-hidden="true">{{ $i + 1 }}</span>
                    <h3>{{ $step['title'] }}</h3>
                    <p>{{ $step['text'] }}</p>
                </li>
                @endforeach
            </ol>
        </div>
    </section>


    {{-- ═══════════════════════════════════════════════════════════════
         GET THE APP — iPhone (TestFlight) and Android (Google Play testing)

         Layout-critical rules are scoped to #get-the-app so that drift in the
         pre-compiled app-landing.css cannot break the section.
    ═══════════════════════════════════════════════════════════════ --}}
    <style>
        #get-the-app { background: linear-gradient(160deg, #a8f0c4 0%, #c0f5d6 45%, #c8a8f0 100%); }
        #get-the-app .gta-inner { position: relative; z-index: 10; max-width: 64rem; margin: 0 auto; }
        #get-the-app .gta-header { text-align: center; margin-bottom: 3rem; }
        #get-the-app .gta-title { font-family: 'Space Grotesk', system-ui, sans-serif; font-weight: 900; letter-spacing: -0.04em; line-height: 0.95; font-size: clamp(2.25rem, 6vw, 3.75rem); margin: 0; }
        #get-the-app .gta-lead { margin-top: 1.25rem; max-width: 38rem; margin-left: auto; margin-right: auto; font-size: 1rem; color: #444; font-weight: 500; }
        @media (min-width: 768px) { #get-the-app .gta-lead { font-size: 1.125rem; } }
        #get-the-app .gta-grid { display: grid; grid-template-columns: 1fr; gap: 2rem; }
        @media (min-width: 768px) { #get-the-app .gta-grid { grid-template-columns: 1fr 1fr; } }
        #get-the-app .gta-card { display: flex; flex-direction: column; background: #fff; border: 3px solid #0a0a0a; box-shadow: 8px 8px 0 #0a0a0a; border-radius: 1.5rem; padding: 1.75rem; min-width: 0; }
        @media (min-width: 768px) { #get-the-app .gta-card { padding: 2.25rem; } }
        #get-the-app .gta-tag { align-self: flex-start; display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.3rem 0.85rem; border-radius: 9999px; background: #0a0a0a; color: #fff; font-family: 'JetBrains Mono', monospace; font-weight: 700; font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.08em; margin-bottom: 1rem; }
        #get-the-app .gta-tag .dot { width: 0.5rem; height: 0.5rem; border-radius: 9999px; background: #ccff00; }
        #get-the-app .gta-platform { font-family: 'Space Grotesk', system-ui, sans-serif; font-weight: 900; letter-spacing: -0.03em; line-height: 1.1; font-size: 1.75rem; margin: 0; }
        #get-the-app .gta-body { margin: 0.5rem 0 0; font-size: 0.95rem; color: #444; }
        #get-the-app .gta-steps { list-style: none; margin: 1rem 0 0; padding: 0; display: grid; gap: 1.25rem; }
        #get-the-app .gta-step-head { display: flex; align-items: center; gap: 0.75rem; }
        #get-the-app .gta-num { display: inline-flex; width: 2rem; height: 2rem; align-items: center; justify-content: center; border: 3px solid #0a0a0a; border-radius: 0.6rem; font-family: 'Space Grotesk', system-ui, sans-serif; font-weight: 900; font-size: 1rem; flex-shrink: 0; }
        #get-the-app .gta-num-1 { background: #ccff00; }
        #get-the-app .gta-num-2 { background: #c8a8f0; }
        #get-the-app .gta-step-text { margin: 0; font-size: 0.95rem; color: #444; }
        #get-the-app .gta-cta { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; align-self: flex-start; margin-top: 1.25rem; padding: 0.85rem 1.4rem; border: 3px solid #0a0a0a; border-radius: 9999px; background: #0a0a0a; color: #fff; font-weight: 700; font-size: 1rem; text-decoration: none; box-shadow: 6px 6px 0 #0a0a0a; transition: transform 0.15s, box-shadow 0.15s; }
        #get-the-app .gta-cta:hover { transform: translate(-2px, -2px); box-shadow: 8px 8px 0 #0a0a0a; }
        #get-the-app .gta-cta:active { transform: translate(2px, 2px); box-shadow: 2px 2px 0 #0a0a0a; }
        #get-the-app .gta-step .gta-cta { margin-top: 0.75rem; }
        #get-the-app .gta-play { display: inline-flex; align-self: flex-start; margin-top: 0.75rem; padding: 0.4rem 0.6rem; background: #0a0a0a; border: 3px solid #0a0a0a; border-radius: 0.75rem; box-shadow: 6px 6px 0 #0a0a0a; transition: transform 0.15s, box-shadow 0.15s; }
        #get-the-app .gta-play:hover { transform: translate(-2px, -2px); box-shadow: 8px 8px 0 #0a0a0a; }
        #get-the-app .gta-play img { display: block; height: 40px; width: auto; }
        #get-the-app .gta-note { margin-top: 1rem; font-size: 0.85rem; color: #666; }
    </style>

    <section id="get-the-app" class="relative px-5 py-20 md:py-28 overflow-hidden">
        <div class="gta-inner">

            <header class="gta-header">
                <h2 class="gta-title">Get the test app</h2>
                <p class="gta-lead">
                    {{ $brand }} is in testing on iPhone and Android. Anyone with the link can join, and the test versions are free.
                </p>
            </header>

            <div class="gta-grid">

                {{-- iPhone: TestFlight public link --}}
                <div class="gta-card">
                    <span class="gta-tag"><span class="dot"></span>Test version</span>
                    <h3 class="gta-platform">iPhone</h3>
                    <p class="gta-body">
                        The iPhone test version comes through Apple's TestFlight app. Open the link on your iPhone and follow the steps to install {{ $brand }}.
                    </p>
                    <a href="{{ $testFlightUrl }}" target="_blank" rel="noopener noreferrer" class="gta-cta">
                        Join the iPhone test
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M7 17L17 7M17 7H8M17 7v9"/></svg>
                    </a>
                </div>

                {{-- Android: Google Play testing, two steps --}}
                <div class="gta-card">
                    <span class="gta-tag"><span class="dot"></span>Test version</span>
                    <h3 class="gta-platform">Android</h3>
                    <p class="gta-body">The Android test version comes through Google Play. It takes two steps.</p>
                    <ol class="gta-steps">
                        <li class="gta-step">
                            <div class="gta-step-head">
                                <span class="gta-num gta-num-1" aria-hidden="true">1</span>
                                <p class="gta-step-text">Join the test on your phone or your computer.</p>
                            </div>
                            <a href="{{ $androidOptInUrl }}" target="_blank" rel="noopener noreferrer" class="gta-cta">
                                Join the Android test
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M7 17L17 7M17 7H8M17 7v9"/></svg>
                            </a>
                        </li>
                        <li class="gta-step">
                            <div class="gta-step-head">
                                <span class="gta-num gta-num-2" aria-hidden="true">2</span>
                                <p class="gta-step-text">Then install {{ $brand }} from Google Play on your Android phone.</p>
                            </div>
                            <a href="{{ $androidInstallUrl }}" target="_blank" rel="noopener noreferrer" aria-label="Get {{ $brand }} on Google Play" class="gta-play">
                                <img src="https://play.google.com/intl/en_us/badges/static/images/badges/en_badge_web_generic.png" alt="Get it on Google Play" loading="lazy">
                            </a>
                        </li>
                    </ol>
                    <p class="gta-note">Google Play shows &ldquo;Item not found&rdquo; until you join the test.</p>
                </div>
            </div>
        </div>
    </section>


    {{-- ═══════════════════════════════════════════════════════════════
         FAQ
    ═══════════════════════════════════════════════════════════════ --}}
    <section id="faq" class="px-5 py-20 md:py-28 bg-bg-tertiary">
        <div class="mx-auto max-w-3xl">
            <h2 class="z-h2 text-center" style="margin-bottom: 2.5rem;">Questions and answers</h2>

            <div class="flex flex-col gap-4">
                @foreach($faqs as $i => $faq)
                <div class="overflow-hidden bg-white bru-card rounded-3xl">
                    <h3 class="m-0">
                        <button onclick="toggleFaq({{ $i }})" class="w-full flex items-center justify-between px-6 py-5 text-left"
                                id="faq-q-{{ $i }}" aria-expanded="false" aria-controls="faq-{{ $i }}">
                            <span class="text-lg md:text-xl font-bold pr-4 font-heading tracking-tighter">{{ $faq['q'] }}</span>
                            <span class="faq-toggle text-2xl font-black flex-shrink-0 w-10 h-10 flex items-center justify-center rounded-xl bg-bg-tertiary bru-border"
                                  id="faq-icon-{{ $i }}" aria-hidden="true">+</span>
                        </button>
                    </h3>
                    <div class="faq-answer" id="faq-{{ $i }}" role="region" aria-labelledby="faq-q-{{ $i }}">
                        <div class="px-6 pb-5 text-base text-text-sec" style="border-top: 2px solid #e5e5e5;">
                            <p class="pt-4">{{ $faq['a'] }}</p>
                        </div>
                    </div>
                </div>
                @endforeach
            </div>

            {{-- FAQPage JSON-LD, built from the same $faqs as the visible list --}}
            <x-schema type="faq" :data="array_map(fn($f) => ['question' => $f['q'], 'answer' => $f['a']], $faqs)" />
        </div>
    </section>


    {{-- ═══════════════════════════════════════════════════════════════
         NEWS BY EMAIL
    ═══════════════════════════════════════════════════════════════ --}}
    <section id="cta" class="relative px-5 py-20 md:py-28 overflow-hidden bg-acid">
        <div class="relative z-10 mx-auto max-w-3xl text-center">
            <h2 class="z-h2">Get news from {{ $brand }}</h2>
            <p class="text-base md:text-lg mb-10 max-w-xl mx-auto text-text-sec font-body">
                Leave your email, and we will write when there is news about {{ $brand }}. We only write when we launch something.
            </p>

            <form id="early-access-form" class="flex flex-col sm:flex-row gap-3 max-w-lg mx-auto" aria-label="Sign up for news by email">
                <label for="ea-email" class="sr-only">Email address</label>
                <input type="email" id="ea-email" name="email" required placeholder="your@email.com"
                       class="flex-1 px-6 py-4 text-base outline-none placeholder:text-black/30 bg-white bru-border hs-4 rounded-full">
                <button type="submit"
                        class="btn-hover px-8 py-4 text-base font-bold rounded-full text-white bg-obsidian bru-border hs-4">
                    Notify me
                </button>
            </form>

            <div id="early-access-success" class="hidden">
                <div class="inline-block px-8 py-5 rounded-full text-lg font-bold bg-white bru-card text-obsidian">
                    Almost done. Check your inbox and confirm your email address.
                </div>
            </div>

            <div id="early-access-error" class="hidden mt-4">
                <p class="text-sm text-z-red font-medium">Something went wrong. Please try again.</p>
            </div>
        </div>
    </section>

    </main>

    {{-- ═══════════════════════════════════════════════════════════════
         FOOTER
    ═══════════════════════════════════════════════════════════════ --}}
    <footer class="relative px-5 pt-12 pb-20 md:pt-16 md:pb-28 overflow-hidden bg-white" style="border-top: 8px solid #0a0a0a;">
        {{-- Giant watermark --}}
        <span class="absolute left-1/2 -translate-x-1/2 pointer-events-none select-none font-black font-heading tracking-tighter"
              style="font-size: 10vw; opacity: 0.04; line-height: 1; white-space: nowrap; bottom: 1.5rem;" aria-hidden="true">
            {{ $brand }}
        </span>

        <div class="relative z-10 mx-auto max-w-6xl flex flex-col md:flex-row items-start md:items-center justify-between gap-8">
            {{-- Logo --}}
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl text-xl font-black font-heading tracking-tighter bg-mint bru-border hs-4">
                    Z
                </div>
                <span class="text-2xl font-black font-heading tracking-tighter">{{ $brand }}</span>
            </div>

            {{-- Center CTA --}}
            <a href="#get-the-app" class="btn-hover rounded-full px-6 py-2.5 text-sm font-bold bg-acid bru-border text-obsidian">
                Get the app
            </a>

            {{-- Links --}}
            <div class="flex flex-wrap gap-x-8 gap-y-3">
                @foreach($navLinks as $label => $href)
                <a href="{{ $href }}" class="text-sm font-medium opacity-60 hover:opacity-100 transition-opacity">{{ $label }}</a>
                @endforeach
            </div>
        </div>

        {{-- Legal disclaimer — regulatory status (copy kit Z1 word for word, see docs/REGULATORY-CLAIMS.md) --}}
        <div class="relative z-10 mx-auto max-w-6xl mt-8 pt-6" style="border-top: 2px solid #e5e5e5;">
            <p class="text-xs opacity-30 leading-relaxed max-w-4xl">
                {{ $z1 }} The user is responsible for keeping safe their devices and the Face ID or fingerprint sign-in that they use to approve transactions.
            </p>
            {{-- F1 on finaegis.org (same branch as connect.blade.php) --}}
            @if($isFinAegisSite)
            <p class="text-xs opacity-30 leading-relaxed max-w-4xl mt-3">
                FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.
            </p>
            @endif
        </div>

        <div class="relative z-10 mx-auto max-w-6xl mt-6 pt-6 flex flex-col sm:flex-row items-center justify-between gap-4"
             style="border-top: 2px solid #e5e5e5;">
            {{-- zelta.app names the operator from BRAND_LEGAL_ENTITY (see docs/REGULATORY-CLAIMS.md). --}}
            <p class="text-sm opacity-40">&copy; {{ date('Y') }} {{ $isFinAegisSite ? $brand : config('brand.legal_entity', $brand) }}. All rights reserved.</p>
            <div class="flex flex-wrap justify-center gap-6">
                <a href="mailto:{{ config('brand.support_email', 'info@zelta.app') }}" class="text-sm opacity-40 hover:opacity-100 transition-opacity">Contact</a>
                <a href="{{ config('brand.docs_url') }}" class="text-sm opacity-40 hover:opacity-100 transition-opacity" rel="noopener">Developers</a>
                <a href="{{ route('legal.privacy') }}" class="text-sm opacity-40 hover:opacity-100 transition-opacity">Privacy</a>
                <a href="{{ route('legal.terms') }}" class="text-sm opacity-40 hover:opacity-100 transition-opacity">Terms</a>
                @if(app(\App\Domain\Pricing\Services\PricePage::class)->isPublished())
                <a href="{{ route('prices') }}" class="text-sm opacity-40 hover:opacity-100 transition-opacity">Prices</a>
                @endif
            </div>
        </div>
    </footer>


    {{-- ═══════════════════════════════════════════════════════════════
         SCRIPTS
    ═══════════════════════════════════════════════════════════════ --}}
    <script>
        // ── Mobile menu toggle ──
        const mobileToggle = document.getElementById('mobile-toggle');
        const mobileMenu = document.getElementById('mobile-menu');
        if (mobileToggle && mobileMenu) {
            mobileToggle.addEventListener('click', () => {
                const isOpen = mobileMenu.classList.toggle('open');
                mobileToggle.setAttribute('aria-expanded', isOpen);
                mobileMenu.setAttribute('aria-hidden', !isOpen);
            });
            document.querySelectorAll('.mobile-link').forEach(link => {
                link.addEventListener('click', () => {
                    mobileMenu.classList.remove('open');
                    mobileToggle.setAttribute('aria-expanded', 'false');
                    mobileMenu.setAttribute('aria-hidden', 'true');
                });
            });
        }

        // ── FAQ accordion ──
        function toggleFaq(index) {
            const answer = document.getElementById('faq-' + index);
            const icon = document.getElementById('faq-icon-' + index);
            const isOpen = answer.classList.contains('open');

            // close all
            document.querySelectorAll('.faq-answer').forEach(a => a.classList.remove('open'));
            document.querySelectorAll('.faq-toggle').forEach(t => {
                t.classList.remove('open');
                t.style.background = '#f0f0f0';
            });
            document.querySelectorAll('[aria-controls^="faq-"]').forEach(b => {
                b.setAttribute('aria-expanded', 'false');
            });

            if (!isOpen) {
                answer.classList.add('open');
                icon.classList.add('open');
                icon.style.background = '#ccff00';
                icon.closest('button')?.setAttribute('aria-expanded', 'true');
            }
        }

        // ── News by email form ──
        const eaForm = document.getElementById('early-access-form');
        const eaSuccess = document.getElementById('early-access-success');
        const eaError = document.getElementById('early-access-error');
        if (eaForm) {
            eaForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                eaError.classList.add('hidden');
                const email = eaForm.querySelector('input[name="email"]').value;
                if (!email) return;
                try {
                    const response = await fetch('/subscriber/landing', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ email }),
                    });
                    if (!response.ok) throw new Error('Request failed');
                    eaForm.style.display = 'none';
                    eaSuccess.classList.remove('hidden');
                } catch (err) {
                    console.error('News signup failed:', err);
                    eaError.classList.remove('hidden');
                }
            });
        }
    </script>

</body>
</html>
