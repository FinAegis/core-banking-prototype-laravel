@extends('layouts.public')

@section('title', 'Microfinance Suite - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Microfinance Suite - ' . config('brand.name', 'Zelta'),
        'description' => 'A reference microfinance module with group lending, loan-loss provisions set by days overdue, cooperative share accounts, teller cash, field officer collection sheets and savings interest. It runs in demo mode.',
        'keywords' => 'microfinance, group lending, joint liability, loan loss provisioning, cooperative shares, teller operations, field officer, savings products, financial inclusion, microfinance software, reference implementation',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Microfinance Suite', 'url' => url('/features/microfinance')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="Microfinance Suite">
        <x-slot:before>
            <p class="text-sm text-slate-400">Financial Inclusion</p>
        </x-slot:before>
        <p>
            This module models the work of a microfinance institution. It covers group lending, loan-loss provisions, cooperative share accounts, teller cash, field officers and savings products in one API. It is a reference implementation at the logic layer. It runs in demo mode and is switched off on the production site.
        </p>
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get Started
            </a>
            <a href="#modules" class="btn-outline btn-lg">
                Explore Modules
            </a>
        </x-slot:actions>
    </x-site.hero>

    <!-- Module Overview -->
    <section id="modules" class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Six Parts of Microfinance</h2>
            <p class="site-lead max-w-2xl mb-12">
                The module has six parts that work together. They range from collections in the field to provisions for overdue loans.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                <!-- Group Lending -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-5">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Group Lending</h3>
                    <p class="text-slate-500 text-sm mb-4">In group lending, members share responsibility for each other's loans. The module manages the groups and their centres. It also schedules meetings and records who attended.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Groups of 5 to 30 members by default</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Each group can belong to a centre</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Meetings and attendance</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Groups are created, activated and closed</li>
                    </ul>
                </div>

                <!-- Loan-Loss Provisioning -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-5">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Loan-Loss Provisioning</h3>
                    <p class="text-slate-500 text-sm mb-4">A provision sets money aside for loans that may not be repaid. The module puts each loan in one of four categories by how many days it is overdue. Each category has its own provision rate, which you can change.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Standard / Substandard / Doubtful / Loss</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>A provision rate for each category</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>All loans reclassified by days overdue</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Write-off with a recorded reason</li>
                    </ul>
                </div>

                <!-- Share Accounts -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-5">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Share Accounts</h3>
                    <p class="text-slate-500 text-sm mb-4">Members of a cooperative hold shares in it. The module opens share accounts and handles share purchases and redemptions. It also calculates dividends and credits them to the share account.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Nominal value of 100 for each share by default</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Share purchase and redemption</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Dividend calculation</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Dividend credited to the share account</li>
                    </ul>
                </div>

                <!-- Teller Operations -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-5">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Teller Operations</h3>
                    <p class="text-slate-500 text-sm mb-4">Each teller has a cash vault with a balance. The module records cash coming in and going out. It refuses a payout that is larger than the vault balance.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Vault balance for each teller</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Cash in and cash out with a balance check</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Teller registration and deactivation</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Vault reconciliation</li>
                    </ul>
                </div>

                <!-- Field Officer -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-5">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Field Officer Tools</h3>
                    <p class="text-slate-500 text-sm mb-4">Field officers visit groups and collect repayments. The module assigns each officer a territory and generates collection sheets. Officers record what they collected, and a sync updates their client count.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Territory assignment</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Daily collection sheet generation</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Collections recorded against the sheet</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Client count and last sync time for each officer</li>
                    </ul>
                </div>

                <!-- Savings Products -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-5">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Savings Products</h3>
                    <p class="text-slate-500 text-sm mb-4">The savings part calculates simple and compound interest. It also marks accounts as dormant after a period without activity.</p>
                    <ul class="space-y-1 text-xs text-slate-500">
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Simple and compound interest</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Dormant after 180 days without activity by default</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Compounding daily, weekly, monthly, quarterly or yearly</li>
                        <li class="flex items-center"><svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Simple interest calculated with exact decimals</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Provisioning Detail -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Loan Classification</h2>
            <p class="site-lead max-w-2xl mb-12">
                The module puts each loan in a category by how many days it is overdue. It then calculates the provision with the rate for that category. This is a simple days-overdue model. It does not calculate expected credit losses under international financial reporting standards.
            </p>

            <div class="max-w-3xl">
                <div class="card-elevated overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 text-slate-900 border-b border-slate-200">
                            <tr>
                                <th class="text-left px-6 py-4 font-semibold">Category</th>
                                <th class="text-left px-6 py-4 font-semibold">Days overdue</th>
                                <th class="text-left px-6 py-4 font-semibold">Default Rate</th>
                                <th class="text-left px-6 py-4 font-semibold">Status</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-slate-200">
                            <tr>
                                <td class="px-6 py-4 font-medium text-slate-900">Standard</td>
                                <td class="px-6 py-4 text-slate-500">Under 90 days</td>
                                <td class="px-6 py-4 font-mono text-slate-700">1%</td>
                                <td class="px-6 py-4"><span class="bg-emerald-50 text-emerald-700 text-xs font-medium px-2 py-1 rounded">Performing</span></td>
                            </tr>
                            <tr>
                                <td class="px-6 py-4 font-medium text-slate-900">Substandard</td>
                                <td class="px-6 py-4 text-slate-500">90 to 179 days</td>
                                <td class="px-6 py-4 font-mono text-slate-700">5%</td>
                                <td class="px-6 py-4"><span class="bg-amber-50 text-amber-700 text-xs font-medium px-2 py-1 rounded">Watch</span></td>
                            </tr>
                            <tr>
                                <td class="px-6 py-4 font-medium text-slate-900">Doubtful</td>
                                <td class="px-6 py-4 text-slate-500">180 to 364 days</td>
                                <td class="px-6 py-4 font-mono text-slate-700">50%</td>
                                <td class="px-6 py-4"><span class="bg-red-50 text-red-700 text-xs font-medium px-2 py-1 rounded">Non-performing</span></td>
                            </tr>
                            <tr>
                                <td class="px-6 py-4 font-medium text-slate-900">Loss</td>
                                <td class="px-6 py-4 text-slate-500">365 days or more</td>
                                <td class="px-6 py-4 font-mono text-slate-700">100%</td>
                                <td class="px-6 py-4"><span class="bg-red-100 text-red-800 text-xs font-medium px-2 py-1 rounded">Write-off</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-sm text-slate-500 mt-4">You can change every threshold and provision rate in the settings.</p>
            </div>
        </div>
    </section>

    <x-site.cta title="Study Microfinance in Open-Source Code">
        The module covers group lending, provisions, shares, tellers, field officers and savings. Every part is available through the API.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">Create a Sandbox Account</a>
            <a href="{{ route('developers') }}" class="btn-outline-dark btn-lg">View API Docs</a>
        </x-slot:actions>
    </x-site.cta>

@endsection
