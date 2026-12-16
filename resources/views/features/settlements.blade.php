@extends('layouts.public')

@section('title', 'Instant Settlements - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Instant Settlements - ' . config('brand.name', 'Zelta'),
        'description' => 'The settlement engine records a transfer between two ledger accounts as soon as it passes its checks. It is a reference implementation and does not connect to live payment schemes.',
        'keywords' => 'instant settlements, ledger settlement, event sourcing, internal transfers, payment processing, ' . config('brand.name', 'Zelta'),
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Instant Settlements', 'url' => url('/features/settlements')]
    ]" />
@endsection

@push('styles')
<style>
    .timeline-item {
        position: relative;
        padding-left: 2rem;
    }
    .timeline-item::before {
        content: '';
        position: absolute;
        left: 0;
        top: 0.5rem;
        bottom: -2rem;
        width: 2px;
        background: #e2e8f0;
    }
    .timeline-item:last-child::before {
        display: none;
    }
    .timeline-dot {
        position: absolute;
        left: -0.5rem;
        top: 0.5rem;
        width: 1rem;
        height: 1rem;
        background: #2563eb;
        border-radius: 50%;
        border: 3px solid white;
    }
</style>
@endpush

@section('content')

    <x-site.hero title="Instant Settlements">
        <p>
            The settlement engine moves money between accounts on the same ledger. A transfer is recorded as soon as it passes its checks, at any hour of the day.
        </p>
    </x-site.hero>

    <!-- Speed Comparison -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Internal Ledger and External Rails</h2>
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-12 items-center">
                <div>
                    <h3 class="font-display text-2xl font-bold mb-6">What Settles on the {{ config('brand.name', 'Zelta') }} Ledger</h3>
                    <div class="space-y-6">
                        <div>
                            <div class="flex justify-between mb-2">
                                <span class="font-semibold">Between Ledger Accounts</span>
                                <span class="text-slate-900 font-semibold">At once</span>
                            </div>
                            <div class="relative">
                                <div class="w-full bg-slate-200 rounded-full h-3">
                                    <div class="bg-blue-600 h-3 rounded-full" style="width: 95%"></div>
                                </div>
                                <div class="text-sm text-slate-500 mt-1">Both accounts are on the same ledger, so no outside system takes part.</div>
                            </div>
                        </div>
                        
                        <div>
                            <div class="flex justify-between mb-2">
                                <span class="font-semibold">Cross-Border Models</span>
                                <span class="text-slate-900 font-semibold">Modelled</span>
                            </div>
                            <div class="relative">
                                <div class="w-full bg-slate-200 rounded-full h-3">
                                    <div class="bg-blue-600 h-3 rounded-full" style="width: 90%"></div>
                                </div>
                                <div class="text-sm text-slate-500 mt-1">The payment rail modules model these transfers. They do not connect to live schemes.</div>
                            </div>
                        </div>
                        
                        <div>
                            <div class="flex justify-between mb-2">
                                <span class="font-semibold">Cross-Currency</span>
                                <span class="text-slate-900 font-semibold">At once</span>
                            </div>
                            <div class="relative">
                                <div class="w-full bg-slate-200 rounded-full h-3">
                                    <div class="bg-blue-600 h-3 rounded-full" style="width: 92%"></div>
                                </div>
                                <div class="text-sm text-slate-500 mt-1">The ledger converts the amount at the current exchange rate.</div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="bg-slate-50 rounded-xl border border-slate-200 p-8">
                    <h4 class="text-xl font-bold text-slate-900 mb-6">How the Ledger Keeps Records</h4>
                    <div class="space-y-3 text-slate-600">
                        <p>Every posting is stored as an event, and each transfer carries a hash.</p>
                        <p>The history can be rebuilt from the events.</p>
                        <p>The internal ledger runs at any hour.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- How It Works -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">How a Settlement Runs</h2>
            
            <div class="max-w-3xl">
                <div class="space-y-8 pl-2">
                    <div class="timeline-item">
                        <div class="timeline-dot"></div>
                        <div class="card-feature p-6">
                            <h4 class="font-bold text-lg text-slate-900 mb-2">1. Transaction Initiated</h4>
                            <p class="text-slate-500">A user starts a transfer in the app or through the API. The request is validated first.</p>
                        </div>
                    </div>
                    
                    <div class="timeline-item">
                        <div class="timeline-dot"></div>
                        <div class="card-feature p-6">
                            <h4 class="font-bold text-lg text-slate-900 mb-2">2. Checks</h4>
                            <p class="text-slate-500">The platform checks the balance and screens the transfer for compliance and fraud.</p>
                        </div>
                    </div>
                    
                    <div class="timeline-item">
                        <div class="timeline-dot"></div>
                        <div class="card-feature p-6">
                            <h4 class="font-bold text-lg text-slate-900 mb-2">3. Atomic Processing</h4>
                            <p class="text-slate-500">The transfer is stored as one event. Either the whole transfer is recorded or nothing is.</p>
                        </div>
                    </div>
                    
                    <div class="timeline-item">
                        <div class="timeline-dot"></div>
                        <div class="card-feature p-6">
                            <h4 class="font-bold text-lg text-slate-900 mb-2">4. Notification</h4>
                            <p class="text-slate-500">Balances update and webhooks tell the parties that the transfer is done.</p>
                        </div>
                    </div>
                </div>
                
                <div class="mt-12">
                    <div class="inline-flex items-center rounded-full border border-slate-200 bg-white px-5 py-2.5 text-slate-700">
                        <svg class="w-5 h-5 mr-2 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                        </svg>
                        <span class="font-semibold">All four steps run inside the platform</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Features -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Settlement Features</h2>
            
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div>
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Ledger Finality</h3>
                    <p class="text-slate-500">A confirmed ledger entry cannot be changed. A correction is a new entry.</p>
                </div>
                
                <div>
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Cross-Border Models</h3>
                    <p class="text-slate-500">The same engine can model cross-border transfers.</p>
                </div>
                
                <div>
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">24/7 Operations</h3>
                    <p class="text-slate-500">The internal ledger does not close for weekends or holidays. External rails keep their own hours.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Technology Stack -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">How It Is Built</h2>
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-12">
                <div>
                    <h3 class="font-display text-2xl font-bold mb-6">Event Sourcing Architecture</h3>
                    <ul class="space-y-3 text-slate-500">
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            Every financial operation is kept in the audit trail
                        </li>
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            Transaction history is written to an append-only audit log, and each transfer carries a hash
                        </li>
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            Events can be replayed to rebuild the state after a failure
                        </li>
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            Events are streamed so other services hear about them at once
                        </li>
                    </ul>
                </div>
                
                <div>
                    <h3 class="font-display text-2xl font-bold mb-6">Performance</h3>
                    <ul class="space-y-3 text-slate-500">
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            Redis caches data that is read often
                        </li>
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            Database tables are indexed for the common queries
                        </li>
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            You can add more application servers when load grows
                        </li>
                        <li class="flex items-start">
                            <span class="text-blue-600 mr-2">•</span>
                            Queue workers can run on several machines
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Use Cases -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Use Cases</h2>
            
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-8">
                <div class="bg-slate-50 rounded-xl border border-slate-200 p-6">
                    <h4 class="font-bold text-lg text-slate-900 mb-3">E-commerce</h4>
                    <p class="text-slate-500">A shop can confirm a payment between ledger accounts at once.</p>
                </div>
                <div class="bg-slate-50 rounded-xl border border-slate-200 p-6">
                    <h4 class="font-bold text-lg text-slate-900 mb-3">Payroll</h4>
                    <p class="text-slate-500">You can model a payroll run across many accounts.</p>
                </div>
                <div class="bg-slate-50 rounded-xl border border-slate-200 p-6">
                    <h4 class="font-bold text-lg text-slate-900 mb-3">Trading</h4>
                    <p class="text-slate-500">A trade can settle on the ledger as soon as it is matched.</p>
                </div>
                <div class="bg-slate-50 rounded-xl border border-slate-200 p-6">
                    <h4 class="font-bold text-lg text-slate-900 mb-3">Remittances</h4>
                    <p class="text-slate-500">You can model money sent home across borders.</p>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Try the Settlement Engine">
        You can try the settlement engine in the sandbox. The sandbox uses test data only.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Start Now
            </a>
            <a href="{{ route('developers') }}" class="btn-outline-dark btn-lg">
                Developer Docs
            </a>
        </x-slot:actions>
    </x-site.cta>

@endsection