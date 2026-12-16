@extends('layouts.public')

@section('title', 'Banking-as-a-Service - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Banking-as-a-Service - ' . config('brand.name', 'Zelta'),
        'description' => 'The banking-as-a-service module lets partners build financial products on ' . config('brand.name', 'Zelta') . ' open-source software. It has partner APIs, generated client code, embeddable widgets and branding for each partner.',
        'keywords' => 'Banking-as-a-Service, partner APIs, SDK generation, embeddable widgets, white-label, billing, marketplace, ' . config('brand.name', 'Zelta'),
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Banking-as-a-Service', 'url' => url('/features/baas-platform')]
    ]" />
@endsection


@section('content')

    <x-site.hero title="Banking-as-a-Service Software">
        <p>
            This module lets you offer the platform to partners under their own brand. It covers partner onboarding, usage billing and branding for each partner.
        </p>
        <x-slot:note>
            <div class="notice-demo" role="note">
                FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.
            </div>
        </x-slot:note>
    </x-site.hero>

    <!-- Overview Cards -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Partner APIs</h3>
                    <p class="text-slate-500">Partner APIs cover onboarding, the partner dashboard and usage metering. Partners use them to build their products on your deployment.</p>
                </div>

                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Client Library Generation</h3>
                    <p class="text-slate-500">The module generates client code from the OpenAPI specification. It supports TypeScript, Python, Java, Go, C# and PHP, so client code stays in step with the API.</p>
                </div>

                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">White-Label Branding</h3>
                    <p class="text-slate-500">Each partner can set its own logo, colours and custom domain. The widgets then appear in the partner's brand.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Partner APIs Detail -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Partner Platform</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-12 items-center">
                <div>
                    <p class="site-lead mb-6">
                        The partner platform lets partners connect, watch their usage and grow their products. Partners sign up by themselves and get a sandbox to test in.
                    </p>
                    <div class="space-y-4">
                        <div class="flex items-start">
                            <span class="step-num mr-4">1</span>
                            <div>
                                <h4 class="font-semibold mb-1">Partner Onboarding</h4>
                                <p class="text-slate-500">A partner registers and goes through business verification checks. The module then issues API keys and sets up a sandbox for the partner.</p>
                            </div>
                        </div>
                        <div class="flex items-start">
                            <span class="step-num mr-4">2</span>
                            <div>
                                <h4 class="font-semibold mb-1">Partner Dashboard</h4>
                                <p class="text-slate-500">The dashboard shows each partner its usage, transactions and invoices.</p>
                            </div>
                        </div>
                        <div class="flex items-start">
                            <span class="step-num mr-4">3</span>
                            <div>
                                <h4 class="font-semibold mb-1">Usage Metering</h4>
                                <p class="text-slate-500">The module counts each partner's API calls. Billing uses those counts, so partners can see what they pay for.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6 text-slate-900">Generated Client Languages</h3>
                    <div class="grid grid-cols-2 gap-4">
                        <div class="p-4 bg-slate-50 rounded-lg">
                            <div class="text-2xl font-bold text-slate-900 mb-1">TS</div>
                            <p class="text-sm text-slate-500">TypeScript</p>
                            <p class="text-xs text-slate-500 mt-1">Generated client</p>
                        </div>
                        <div class="p-4 bg-slate-50 rounded-lg">
                            <div class="text-2xl font-bold text-slate-900 mb-1">Py</div>
                            <p class="text-sm text-slate-500">Python</p>
                            <p class="text-xs text-slate-500 mt-1">Generated client</p>
                        </div>
                        <div class="p-4 bg-slate-50 rounded-lg">
                            <div class="text-2xl font-bold text-slate-900 mb-1">Java</div>
                            <p class="text-sm text-slate-500">Java</p>
                            <p class="text-xs text-slate-500 mt-1">Generated client</p>
                        </div>
                        <div class="p-4 bg-slate-50 rounded-lg">
                            <div class="text-2xl font-bold text-slate-900 mb-1">Go</div>
                            <p class="text-sm text-slate-500">Go</p>
                            <p class="text-xs text-slate-500 mt-1">Generated client</p>
                        </div>
                        <div class="p-4 bg-slate-50 rounded-lg col-span-2">
                            <div class="text-2xl font-bold text-slate-900 mb-1">PHP and C#</div>
                            <p class="text-sm text-slate-500">PHP and C#</p>
                            <p class="text-xs text-slate-500 mt-1">Generated clients</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Widgets and Marketplace -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Embeddable Widgets and Marketplace</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6 text-slate-900">Embeddable Widgets</h3>
                    <ul class="space-y-4">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Ready-Made Widgets</h4>
                                <p class="text-slate-600">Ready-made widgets cover a payment form, a checkout, an account balance, a transfer and an account summary.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Theme Customization</h4>
                                <p class="text-slate-600">Partners change the look through their branding settings and their own CSS.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Event Callbacks</h4>
                                <p class="text-slate-600">JavaScript events tell the partner's page what happens inside a widget.</p>
                            </div>
                        </li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6 text-slate-900">Integration Marketplace</h3>
                    <ul class="space-y-4">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Pre-Built Integrations</h4>
                                <p class="text-slate-600">The marketplace lists integrations, such as payment processors, identity-check providers and analytics tools.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Switch On and Off</h4>
                                <p class="text-slate-600">A partner can switch each integration on or off and test its connection.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Custom Extensions</h4>
                                <p class="text-slate-600">You can add your own integrations to the marketplace list.</p>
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
            <h2 class="site-h2 mb-12">Platform Capabilities</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6">Billing and Invoicing</h3>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Pricing by partner tier, with limits you can set</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Invoices generated for each billing period</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Discounts for longer billing cycles</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Monthly API call allowance for each tier</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Rate limits for each tier</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>A billing currency set by the operator</span>
                        </li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6">White-Label Features</h3>
                    <ul class="space-y-3">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>A custom domain for each partner</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Logos, favicons and colours for each partner</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>The partner's own support contact and legal links</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Features switched on by partner tier</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Custom CSS and JavaScript for each partner</span>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Widget settings for each partner</span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Build Your Own Financial Product">
        You can build on {{ config('brand.name', 'Zelta') }} open-source software under your own brand. Licensing and regulatory compliance are the responsibility of the operator of each deployment.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Create a Sandbox Account
            </a>
            <a href="{{ route('developers') }}" class="btn-outline-dark btn-lg">
                Partner Documentation
            </a>
        </x-slot:actions>
    </x-site.cta>

@endsection
