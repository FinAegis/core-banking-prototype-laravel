@extends('layouts.public')

@section('title', 'Global Currency Unit (GCU) Demo | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Global Currency Unit (GCU) Demo',
        'description' => 'The Global Currency Unit is a software demonstration built with FinAegis. It shows how a unit valued against a weighted basket of reference assets could work. The basket values and votes in the demo are simulated.',
        'keywords' => 'GCU demo, global currency unit, basket-referenced unit, reference implementation, FinAegis',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="gcu" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'GCU demo', 'url' => url('/gcu')]
    ]" />
@endsection

@push('styles')
<style>
    .composition-bar {
        transition: width 1.5s ease-out;
    }
    @media (prefers-reduced-motion: reduce) {
        .composition-bar {
            transition: none;
        }
    }
</style>
@endpush

@section('content')

    <x-site.hero title="Global Currency Unit (GCU)">
        <x-slot:before>
            <p class="text-sm text-slate-400">Software demo</p>
        </x-slot:before>
        <p>
            The Global Currency Unit is a software demonstration built with FinAegis. It shows how a unit valued against a weighted basket of reference assets could work.
        </p>
        {{-- F4 GCU disclaimer (see docs/REGULATORY-CLAIMS.md) --}}
        <div class="notice-demo mt-6" role="note">
            The Global Currency Unit (GCU) is a software demonstration — a reference implementation built with FinAegis. It is not issued, offered or sold to anyone and has no monetary value. Any GCU balances, conversions or basket "votes" shown in the demo are simulated. Offering to the public in the EU a token that references a basket of currencies and/or commodities would require authorisation as an asset-referenced token issuer under MiCA (Title III); no such authorisation is held.
        </div>
        <x-slot:actions>
            <a href="#how-it-works" class="btn-primary btn-lg">
                How the demo works
            </a>
        </x-slot:actions>
        <x-slot:note>
            <!-- Stats Row -->
            <div class="grid grid-cols-1 gap-6 max-w-xs">
                <div class="card-dark p-4">
                    <div class="font-display text-3xl font-bold text-white">{{ count($compositionData['composition'] ?? config('platform.gcu.composition')) }}</div>
                    <div class="text-slate-400 text-sm mt-1">Reference assets</div>
                </div>
            </div>
        </x-slot:note>
        <x-slot:aside>
            <!-- GCU Symbol Card -->
            <div class="card-dark p-8 w-full max-w-sm lg:ml-auto">
                <div class="mb-6">
                    <div class="font-display text-7xl font-bold text-blue-300 mb-4">Ǥ</div>
                    <h3 class="font-display text-2xl font-bold text-white mb-1">Global Currency Unit</h3>
                    <p class="text-slate-400 text-sm">Software demonstration</p>
                </div>
                <div class="card-dark p-4">
                    <p class="text-sm text-slate-300">The demo calculates a value for the unit from the basket weights. The value is simulated and is not a price.</p>
                    <p class="text-xs text-slate-400 mt-1">This demo unit has no monetary value.</p>
                </div>
            </div>
        </x-slot:aside>
    </x-site.hero>

    <!-- Basket Composition Section -->
    <section id="composition" class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Demo Basket Composition">
                The weights and values below are illustrative.
            </x-site.section-head>

            <!-- Performance Metrics -->
            @if(isset($compositionData['performance']))
            <div class="max-w-4xl mb-12">
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-6">
                    <div class="grid grid-cols-1 gap-6">
                        <div>
                            <div class="text-xs font-medium text-slate-500 mb-1">Simulated Value</div>
                            <div class="font-display text-2xl font-bold text-slate-900">Ǥ{{ number_format($compositionData['performance']['value'], 4) }}</div>
                        </div>
                    </div>
                    @if(isset($compositionData['last_updated']))
                    <div class="mt-4 text-xs text-slate-500">
                        Last updated: {{ \Carbon\Carbon::parse($compositionData['last_updated'])->diffForHumans() }}
                    </div>
                    @endif
                </div>
            </div>
            @endif

            <!-- Composition Visual -->
            <div class="max-w-5xl">
                <div class="grid lg:grid-cols-2 gap-12 items-center mb-12">
                    <!-- Pie Chart -->
                    <div class="card-feature !p-8">
                        <svg viewBox="0 0 200 200" class="w-full h-72">
                            @php
                                $composition = $compositionData['composition'] ?? config('platform.gcu.composition');
                                $colors = [
                                    'USD' => '#4f46e5',
                                    'EUR' => '#7c3aed',
                                    'GBP' => '#9333ea',
                                    'CHF' => '#0d9488',
                                    'JPY' => '#0891b2',
                                    'XAU' => '#d97706'
                                ];
                                $startAngle = 0;
                                $cx = 100;
                                $cy = 100;
                                $r = 80;
                            @endphp
                            @foreach($composition as $currency => $percentage)
                                @php
                                    $angle = ($percentage / 100) * 360;
                                    $endAngle = $startAngle + $angle;
                                    $largeArcFlag = $angle > 180 ? 1 : 0;
                                    $x1 = $cx + $r * cos(deg2rad($startAngle));
                                    $y1 = $cy + $r * sin(deg2rad($startAngle));
                                    $x2 = $cx + $r * cos(deg2rad($endAngle));
                                    $y2 = $cy + $r * sin(deg2rad($endAngle));
                                @endphp
                                <path d="M {{ $cx }} {{ $cy }} L {{ $x1 }} {{ $y1 }} A {{ $r }} {{ $r }} 0 {{ $largeArcFlag }} 1 {{ $x2 }} {{ $y2 }} Z"
                                      fill="{{ $colors[$currency] ?? '#6366f1' }}"
                                      class="hover:opacity-80 transition-opacity"
                                      stroke="white"
                                      stroke-width="2">
                                    <title>{{ $currency }}: {{ $percentage }}%</title>
                                </path>
                                @php $startAngle = $endAngle; @endphp
                            @endforeach
                            <circle cx="100" cy="100" r="50" fill="white" />
                            <text x="100" y="105" text-anchor="middle" dominant-baseline="middle" font-size="28" font-weight="bold" fill="#1e293b">Ǥ</text>
                        </svg>
                        <p class="text-center text-slate-500 text-sm mt-2">Illustrative demo basket</p>
                    </div>

                    <!-- Composition List -->
                    <div class="space-y-4">
                        @php
                            $flags = ['USD' => '🇺🇸', 'EUR' => '🇪🇺', 'GBP' => '🇬🇧', 'CHF' => '🇨🇭', 'JPY' => '🇯🇵', 'XAU' => '🏆'];
                            $names = ['USD' => 'US Dollar', 'EUR' => 'Euro', 'GBP' => 'British Pound', 'CHF' => 'Swiss Franc', 'JPY' => 'Japanese Yen', 'XAU' => 'Gold (Troy Oz)'];
                        @endphp

                        @foreach($composition as $currency => $percentage)
                        <div class="bg-slate-50 border border-slate-200 rounded-xl p-4">
                            <div class="flex items-center justify-between mb-3">
                                <div class="flex items-center space-x-3">
                                    <span class="text-2xl">{{ $flags[$currency] ?? '' }}</span>
                                    <div>
                                        <h4 class="font-semibold text-slate-900 text-sm">{{ $names[$currency] ?? $currency }}</h4>
                                        <p class="text-xs text-slate-500">{{ $currency }}</p>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <span class="text-xl font-bold text-slate-900">{{ $percentage }}%</span>
                                </div>
                            </div>
                            <div class="relative h-2 bg-slate-200 rounded-full overflow-hidden">
                                <div class="composition-bar absolute inset-0 rounded-full"
                                     style="width: {{ $percentage }}%; background-color: {{ $colors[$currency] ?? '#6366f1' }}"></div>
                            </div>
                        </div>
                        @endforeach
                    </div>
                </div>

                <!-- Voting Information -->
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-8">
                    @if(config('platform.gcu.voting_enabled'))
                        @php
                            $nextVoting = \Carbon\Carbon::parse(config('platform.gcu.next_voting_date'));
                            $daysUntil = now()->diffInDays($nextVoting);
                        @endphp
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">Next Demo Basket Poll (simulated)</h3>
                        <div class="flex space-x-8 mb-6">
                            <div>
                                <div class="font-display text-4xl font-bold text-slate-900">{{ $daysUntil }}</div>
                                <div class="text-slate-500 text-sm">Days</div>
                            </div>
                            <div>
                                <div class="font-display text-4xl font-bold text-slate-900">{{ now()->diffInHours($nextVoting) % 24 }}</div>
                                <div class="text-slate-500 text-sm">Hours</div>
                            </div>
                            <div>
                                <div class="font-display text-4xl font-bold text-slate-900">{{ now()->diffInMinutes($nextVoting) % 60 }}</div>
                                <div class="text-slate-500 text-sm">Minutes</div>
                            </div>
                        </div>
                        <a href="{{ route('gcu.voting.index') }}" class="btn-primary">
                            View demo proposals
                        </a>
                    @else
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-6">Governance demo</h3>
                        <p class="text-slate-500 text-sm max-w-2xl">
                            Any GCU balances, conversions or basket "votes" shown in the demo are simulated.
                        </p>
                    @endif
                </div>
            </div>
        </div>
    </section>

    <!-- How It Works -->
    <section id="how-it-works" class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="How the GCU Demo Works">
                In the demo, GCU balances, conversions and basket "votes" are simulated.
            </x-site.section-head>

            <!-- Detail Cards -->
            <div class="grid grid-cols-1 gap-8 max-w-3xl">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold text-slate-900 mb-6">The Governance Demo</h3>
                    <div class="space-y-5">
                        <div class="flex items-start gap-4">
                            <div class="icon-box">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="font-semibold text-slate-900 mb-1">Simulated Basket Polls</h4>
                                <p class="text-slate-500 text-sm">Basket "votes" in the demo are simulated and have no monetary effect.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Explore the GCU demo">
        The demo shows how the FinAegis basket, valuation and governance modules work together.
        <x-slot:actions>
            <a href="{{ route('platform') }}" class="btn-primary btn-lg">
                Learn About the Platform
            </a>
        </x-slot:actions>
        <x-slot:after>
            If you have questions, write to us at <a href="mailto:{{ config('brand.support_email') }}" class="site-link">{{ config('brand.support_email') }}</a>
        </x-slot:after>
    </x-site.cta>

@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    const match = entry.target.getAttribute('style').match(/width: ([\d.]+%)/);
                    if (match) {
                        entry.target.style.width = match[1];
                    }
                }
            });
        });

        document.querySelectorAll('.composition-bar').forEach(bar => {
            observer.observe(bar);
        });
    });
</script>
@endpush
