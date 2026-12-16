@extends('layouts.public')

@section('title', 'Multi-Tenancy - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Multi-Tenancy - ' . config('brand.name', 'Zelta'),
        'description' => 'Multi-tenancy keeps each team\'s data apart in its own tenant database. It is built on stancl/tenancy version 3 and adds settings, data migration and export for each tenant.',
        'keywords' => 'multi-tenancy, tenant isolation, database scoping, data migration, tenant configuration, stancl tenancy, ' . config('brand.name', 'Zelta'),
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Multi-Tenancy', 'url' => url('/features/multi-tenancy')]
    ]" />
@endsection


@section('content')

    <x-site.hero title="Multi-Tenancy">
        <p>
            Multi-tenancy is built on stancl/tenancy version 3. Each team is a tenant with its own database connection and its own settings. This keeps one tenant's data out of another tenant's queries.
        </p>
    </x-site.hero>

    <!-- Overview Cards -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Team-Based Isolation</h3>
                    <p class="text-slate-500">Each tenant's data is scoped at the database level. An organisation works only in its own partition.</p>
                </div>

                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.066 2.573c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.573 1.066c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.066-2.573c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Per-Tenant Configuration</h3>
                    <p class="text-slate-500">Each tenant has its own settings for features, limits and compliance rules. You can change them while the platform runs.</p>
                </div>

                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Data Migration</h3>
                    <p class="text-slate-500">Commands migrate, export and import a tenant's data. Integrity checks run when data moves between environments.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Architecture Detail -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Tenancy Architecture</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-12 items-center">
                <div>
                    <p class="text-lg text-slate-600 mb-6">
                        The {{ config('brand.name', 'Zelta') }} multi-tenancy system isolates teams at the database level. Models that use the <code>UsesTenantConnection</code> trait run their queries on the current tenant's connection. Events and jobs also carry the tenant with them.
                    </p>
                    <div class="space-y-4">
                        <div class="flex items-start">
                            <span class="step-num mr-4">1</span>
                            <div>
                                <h4 class="font-semibold mb-1">Tenant Identification</h4>
                                <p class="text-slate-500">Middleware finds the tenant before any database access. It reads a request header first, then the subdomain, then the signed-in user's team.</p>
                            </div>
                        </div>
                        <div class="flex items-start">
                            <span class="step-num mr-4">2</span>
                            <div>
                                <h4 class="font-semibold mb-1">Connection Switching</h4>
                                <p class="text-slate-500">The trait binds each model to the tenant's database connection. A query cannot reach another tenant's data through that model.</p>
                            </div>
                        </div>
                        <div class="flex items-start">
                            <span class="step-num mr-4">3</span>
                            <div>
                                <h4 class="font-semibold mb-1">Scoped Operations</h4>
                                <p class="text-slate-500">Stored events, queued jobs and broadcasts are scoped to the current tenant as well.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6 text-slate-900">Tenant Operations</h3>
                    <div class="space-y-3 text-slate-600">
                        <p>New tenants are set up automatically.</p>
                        <p>Database migrations run for each tenant.</p>
                        <p>Exports come as JSON, CSV or SQL.</p>
                        <p>Settings can be changed while the platform runs.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Enterprise Features -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Data and Configuration</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6 text-slate-900">Data Management</h3>
                    <ul class="space-y-4">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Tenant Data Migration</h4>
                                <p class="text-slate-600">You can move a tenant's data between environments. Integrity checks run, a failed move can be rolled back, and only allowed tables are copied.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Data Export and Import</h4>
                                <p class="text-slate-600">A tenant's data can be exported as JSON, CSV or SQL and imported again.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Deletion With a Grace Period</h4>
                                <p class="text-slate-600">A deleted tenant is kept for 14 days. It can be restored during that time.</p>
                            </div>
                        </li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6 text-slate-900">Tenant Configuration</h3>
                    <ul class="space-y-4">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Feature Flags</h4>
                                <p class="text-slate-600">You can switch features on or off for one tenant without a new deployment.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Rate Limits and Quotas</h4>
                                <p class="text-slate-600">Each tenant's plan sets its API rate limits and other caps.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Compliance Rules</h4>
                                <p class="text-slate-600">Each tenant can have compliance settings for its own jurisdiction.</p>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Technical Features Checklist -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Technical Implementation</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6">Isolation and Security</h3>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>The <code>UsesTenantConnection</code> trait scopes queries to the tenant</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Middleware enforces the limits of each tenant's plan</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Separation at the database level</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Queues and event broadcasts scoped to the tenant</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>The tenant found from a header, a subdomain or the user's team</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>An audit log for each tenant</span>
                        </li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6">Operations and Tooling</h3>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Artisan commands to set up and manage tenants</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Database migrations run for each tenant</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Events when a tenant is created, suspended or deleted</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Usage metering for each tenant</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>New tenants set up with starting data</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>A 14-day grace period before a deleted tenant is purged</span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Try Multi-Tenancy">
        Multi-tenancy lets one {{ config('brand.name', 'Zelta') }} deployment serve many organisations. Each organisation keeps its own data and its own settings.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Create a Sandbox Account
            </a>
            <a href="{{ route('features') }}" class="btn-outline-dark btn-lg">
                Explore All Features
            </a>
        </x-slot:actions>
    </x-site.cta>

@endsection
