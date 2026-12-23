@extends('layouts.public')

@section('title', 'Double-Entry Ledger Engine - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Double-Entry Ledger Engine - ' . config('brand.name', 'Zelta'),
        'description' => 'A reference double-entry ledger with a database driver and an optional TigerBeetle driver. It has a chart of accounts, journal entries, a trial balance, automatic postings from domain events and reconciliation. It runs in demo mode.',
        'keywords' => 'double-entry ledger, accounting engine, chart of accounts, journal entries, trial balance, TigerBeetle, general ledger posting, reconciliation, financial accounting, ledger software, reference implementation',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Double-Entry Ledger', 'url' => url('/features/ledger')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="Double-Entry Ledger">
        <x-slot:before>
            <p class="text-sm text-slate-400">Reference implementation</p>
        </x-slot:before>
        <p>
            The ledger module does double-entry accounting for the platform. It calculates with exact decimals and comes with a chart of 21 accounts. Domain events post entries to the general ledger by themselves. An optional driver can store entries in TigerBeetle instead of the database. This is a reference implementation. It runs in demo mode and is switched off on the production site.
        </p>
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get Started
            </a>
            <a href="#drivers" class="btn-outline btn-lg">
                Compare Drivers
            </a>
        </x-slot:actions>
    </x-site.hero>

    <!-- One Balance Ledger (v7.19.0) -->
    <section id="balance-ledger" class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-6">One Balance Ledger</h2>
            <div class="max-w-3xl space-y-4 site-lead">
                <p>Version 7.19.0 added one balance ledger for the money that the platform holds for its users. Every change to a custodial balance goes through one posting service.</p>
                <p>The account's own event stream decides whether the money is there. The balance table shows the same numbers as the event stream.</p>
                <p>Each operation carries a stable reference, so a retried payment is booked only once. A daily check compares the balance table with the event stream and reports any balance that drifts.</p>
                <p>This ledger is separate from the double-entry accounting engine described below. It is part of every deployment and is not limited to demo mode.</p>
            </div>
        </div>
    </section>

    <!-- Core Engine -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Core Engine</h2>
            <p class="site-lead max-w-2xl mb-12">
                LedgerService checks every journal entry before it posts it. Debits must equal credits exactly. All arithmetic uses PHP's <code class="text-sm bg-slate-100 px-1 rounded">bcmath</code> extension, so no rounding errors creep in.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold">Journal Entries</h3>
                    </div>
                    <p class="text-slate-500 mb-4">Every financial event creates a balanced journal entry. An entry can have many lines, and either all lines post or none do. Each line has a debit or credit, an account code and an optional description.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>All lines post in one database transaction</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Debits must equal credits before the entry is saved</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Four decimal places with bcmath</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Mistakes are corrected with a reversing entry</li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold">Trial Balance</h3>
                    </div>
                    <p class="text-slate-500 mb-4">A trial balance adds up all journal lines for each account at a chosen date. Total debits and total credits must be equal. This is how the ledger checks itself.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Trial balance at any date</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Balance for each account code</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Account history for a date range</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Available through the API</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Chart of Accounts -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Chart of Accounts</h2>
            <p class="site-lead max-w-2xl mb-12">
                The default chart has 21 accounts of 5 types. You can add your own accounts to it.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-5 gap-4">
                <div class="card-feature !p-5">
                    <h3 class="font-display font-bold text-slate-900 mb-3">Assets</h3>
                    <ul class="space-y-1 text-sm text-slate-600">
                        <li>1000 Assets</li>
                        <li>1100 Cash &amp; Bank</li>
                        <li>1110 Operating Account</li>
                        <li>1120 Settlement Account</li>
                        <li>1200 Loans Receivable</li>
                        <li>1300 Card Receivables</li>
                        <li>1400 Decentralised Finance Positions</li>
                    </ul>
                </div>
                <div class="card-feature !p-5">
                    <h3 class="font-display font-bold text-slate-900 mb-3">Liabilities</h3>
                    <ul class="space-y-1 text-sm text-slate-600">
                        <li>2000 Liabilities</li>
                        <li>2100 Customer Deposits</li>
                        <li>2200 Customer Wallets</li>
                        <li>2300 Pending Settlements</li>
                    </ul>
                </div>
                <div class="card-feature !p-5">
                    <h3 class="font-display font-bold text-slate-900 mb-3">Equity</h3>
                    <ul class="space-y-1 text-sm text-slate-600">
                        <li>3000 Equity</li>
                        <li>3100 Retained Earnings</li>
                    </ul>
                </div>
                <div class="card-feature !p-5">
                    <h3 class="font-display font-bold text-slate-900 mb-3">Revenue</h3>
                    <ul class="space-y-1 text-sm text-slate-600">
                        <li>4000 Revenue</li>
                        <li>4100 Transaction Fees</li>
                        <li>4200 Interest Income</li>
                        <li>4300 Exchange Revenue</li>
                    </ul>
                </div>
                <div class="card-feature !p-5">
                    <h3 class="font-display font-bold text-slate-900 mb-3">Expenses</h3>
                    <ul class="space-y-1 text-sm text-slate-600">
                        <li>5000 Expenses</li>
                        <li>5100 Payment Processing Fees</li>
                        <li>5200 Network Fees</li>
                        <li>5300 Operational Costs</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Drivers -->
    <section id="drivers" class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Storage Drivers</h2>
            <p class="site-lead max-w-2xl mb-12">
                You choose where the ledger stores its entries. Both drivers use the same LedgerService interface, so you can switch without changing your business logic.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <div class="flex items-center justify-between mb-4">
                        <div class="flex items-center">
                            <div class="icon-box mr-4">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4"></path></svg>
                            </div>
                            <div>
                                <h3 class="font-display text-xl font-bold">EloquentDriver</h3>
                                <span class="text-xs text-slate-500">Default, uses your main database</span>
                            </div>
                        </div>
                        <span class="bg-blue-50 text-blue-700 text-xs font-medium px-2 py-1 rounded">Default</span>
                    </div>
                    <p class="text-slate-500 mb-4">This driver stores entries in the main database of the platform, which can be MySQL, MariaDB or PostgreSQL. Postings run inside <code class="text-xs bg-slate-100 px-1 rounded">DB::transaction()</code> and use <code class="text-xs bg-slate-100 px-1 rounded">lockForUpdate()</code> to keep balances consistent. It suits most deployments.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>No extra infrastructure</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Full access to the Eloquent query builder</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>The default driver</li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <div class="flex items-center justify-between mb-4">
                        <div class="flex items-center">
                            <div class="icon-box mr-4">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg>
                            </div>
                            <div>
                                <h3 class="font-display text-xl font-bold">TigerBeetleDriver</h3>
                                <span class="text-xs text-slate-500">Optional</span>
                            </div>
                        </div>
                        <span class="bg-slate-100 text-slate-600 text-xs font-medium px-2 py-1 rounded">Optional</span>
                    </div>
                    <p class="text-slate-500 mb-4">This driver sends postings to a TigerBeetle cluster through an HTTP gateway. An optional driver stores entries in TigerBeetle, a database built for financial transfers.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Optional, switched on with a setting</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Debit and credit lines become TigerBeetle transfers</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Cluster address and timeout are configurable</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Auto-Posting & Reconciliation -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Automatic Posting and Reconciliation</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
                        </div>
                        <h3 class="font-display text-xl font-bold">PostingRuleEngine</h3>
                    </div>
                    <p class="text-slate-500 mb-4">Domain events create general ledger postings through a rule engine. For example, when a payment completes or a fee is charged, the matching journal entry posts by itself.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Posting rules triggered by events</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Debit and credit accounts set for each event</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>No manual posting for routine transactions</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Each entry keeps a reference to its source event</li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        </div>
                        <h3 class="font-display text-xl font-bold">Reconciliation</h3>
                    </div>
                    <p class="text-slate-500 mb-4">Reconciliation compares a general ledger balance with the balance a domain reports, such as a wallet or an account. It saves a report and flags any difference. Someone can then resolve the difference with a note.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>General ledger balance compared with the domain balance</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Differences flagged in a saved report</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>History of past reconciliations for each domain</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Differences resolved with a note</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Study Double-Entry Accounting in Code">
        The engine enforces the accounting rules, so your code can focus on the product. You start with your main database and can move to TigerBeetle later.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">Create a Sandbox Account</a>
            <a href="{{ route('developers') }}" class="btn-outline-dark btn-lg">View API Docs</a>
        </x-slot:actions>
    </x-site.cta>

@endsection
