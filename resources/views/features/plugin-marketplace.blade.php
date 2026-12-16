@extends('layouts.public')

@section('title', 'Plugin Marketplace - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Plugin Marketplace - ' . config('brand.name', 'Zelta'),
        'description' => 'Plugins add features to ' . config('brand.name', 'Zelta') . ' without changing its core code. They run in a sandbox with declared permissions, are scanned for unsafe code and connect through 17 hooks. Administrators manage them in the admin panel or through the API.',
        'keywords' => 'plugin marketplace, extensibility, sandbox execution, security scanner, plugin hooks, ' . config('brand.name', 'Zelta'),
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Plugin Marketplace', 'url' => url('/features/plugin-marketplace')]
    ]" />
@endsection

@push('styles')
<style>
    .hook-badge {
        font-family: 'JetBrains Mono', 'Fira Code', monospace;
    }
</style>
@endpush

@section('content')

    <!-- Hero Section -->
    <section class="bg-fa-navy relative overflow-hidden">
        <div class="absolute inset-0 bg-grid-pattern"></div>
        <div class="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20 lg:py-24">
            <div class="text-center">
                <h1 class="font-display text-5xl lg:text-6xl font-extrabold text-white tracking-tight mb-6">Plugin Marketplace</h1>
                <p class="text-lg text-slate-400 max-w-3xl mx-auto">
                    Plugins add features to {{ config('brand.name', 'Zelta') }} without changing its core code. Each plugin runs in a sandbox and may only use the permissions it declares. The platform scans plugin code before it is switched on, and administrators find, install and manage plugins in one place.
                </p>
            </div>
        </div>
        <div class="absolute bottom-0 left-0 right-0 h-px bg-gradient-to-r from-transparent via-blue-500/20 to-transparent"></div>
    </section>

    <!-- Core Capabilities -->
    <section class="py-20 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="text-3xl font-bold text-center mb-12">Core Capabilities</h2>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="plugin-card card-feature !p-8 text-center">
                    <div class="w-16 h-16 bg-violet-50 rounded-lg flex items-center justify-center mx-auto mb-6">
                        <svg class="w-8 h-8 text-violet-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"></path>
                        </svg>
                    </div>
                    <h3 class="text-xl font-bold mb-3">Plugin Manager</h3>
                    <p class="text-slate-500">The plugin manager installs, enables, disables, updates and removes plugins. It checks version rules between plugins before it installs one. You can use it through the API or the admin panel.</p>
                </div>
                <div class="plugin-card card-feature !p-8 text-center">
                    <div class="w-16 h-16 bg-amber-50 rounded-lg flex items-center justify-center mx-auto mb-6">
                        <svg class="w-8 h-8 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path>
                        </svg>
                    </div>
                    <h3 class="text-xl font-bold mb-3">Sandbox Execution</h3>
                    <p class="text-slate-500">Each plugin declares the permissions it needs. The sandbox then blocks it from anything it did not declare.</p>
                </div>
                <div class="plugin-card card-feature !p-8 text-center">
                    <div class="w-16 h-16 bg-red-50 rounded-lg flex items-center justify-center mx-auto mb-6">
                        <svg class="w-8 h-8 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                        </svg>
                    </div>
                    <h3 class="text-xl font-bold mb-3">Security Scanner</h3>
                    <p class="text-slate-500">The scanner reads plugin code for dangerous patterns before the plugin is switched on. It rates each finding as critical, high, medium or low and writes a detailed report.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Hook System -->
    <section class="py-20 bg-gray-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
                <div>
                    <h2 class="text-3xl font-bold mb-6">17 Integration Hooks</h2>
                    <p class="text-slate-500 mb-6">
                        A hook is a point where the platform tells plugins that something happened. There are 17 hooks, for example when an account is created or a payment completes. Hooks are typed, and plugins can set the order in which they run.
                    </p>
                    <div class="space-y-3">
                        <div class="flex items-center gap-3">
                            <span class="hook-badge bg-violet-100 text-violet-700 text-xs px-2.5 py-1 rounded-full font-medium">account.*</span>
                            <span class="text-slate-500 text-sm">Account created or updated</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="hook-badge bg-blue-100 text-blue-700 text-xs px-2.5 py-1 rounded-full font-medium">payment.*</span>
                            <span class="text-slate-500 text-sm">Payment started, completed or failed</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="hook-badge bg-green-100 text-green-700 text-xs px-2.5 py-1 rounded-full font-medium">compliance.*</span>
                            <span class="text-slate-500 text-sm">Compliance alerts and changes to identity check status</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="hook-badge bg-amber-100 text-amber-700 text-xs px-2.5 py-1 rounded-full font-medium">wallet.*</span>
                            <span class="text-slate-500 text-sm">Wallet created or transfer made</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="hook-badge bg-red-100 text-red-700 text-xs px-2.5 py-1 rounded-full font-medium">order.* loan.* bridge.* defi.*</span>
                            <span class="text-slate-500 text-sm">Exchange orders, loans, cross-chain transfers and decentralised finance positions</span>
                        </div>
                    </div>
                </div>
                <div class="bg-gray-900 rounded-xl p-6 text-sm font-mono text-gray-300 overflow-x-auto">
                    <div class="text-gray-500 mb-2">// Example: Webhook Notifier Plugin</div>
                    <div><span class="text-purple-400">class</span> <span class="text-yellow-300">WebhookNotifierPlugin</span></div>
                    <div>{</div>
                    <div class="ml-4"><span class="text-purple-400">public string</span> <span class="text-blue-300">$name</span> = <span class="text-green-400">'webhook-notifier'</span>;</div>
                    <div class="ml-4"><span class="text-purple-400">public array</span> <span class="text-blue-300">$hooks</span> = [</div>
                    <div class="ml-8"><span class="text-green-400">'payment.completed'</span>,</div>
                    <div class="ml-8"><span class="text-green-400">'account.created'</span>,</div>
                    <div class="ml-4">];</div>
                    <div class="ml-4"><span class="text-purple-400">public array</span> <span class="text-blue-300">$permissions</span> = [</div>
                    <div class="ml-8"><span class="text-green-400">'http:outbound'</span>,</div>
                    <div class="ml-8"><span class="text-green-400">'config:read'</span>,</div>
                    <div class="ml-4">];</div>
                    <div>}</div>
                </div>
            </div>
        </div>
    </section>

    <!-- REST API -->
    <section class="py-20 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="text-3xl font-bold text-center mb-12">Plugin REST API</h2>
            <div class="max-w-3xl mx-auto">
                <div class="bg-gray-50 rounded-xl overflow-hidden">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="bg-gray-100 text-left">
                                <th class="px-6 py-3 font-semibold text-slate-600">Method</th>
                                <th class="px-6 py-3 font-semibold text-slate-600">Endpoint</th>
                                <th class="px-6 py-3 font-semibold text-slate-600">Description</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr>
                                <td class="px-6 py-3"><span class="bg-green-100 text-green-700 px-2 py-0.5 rounded text-xs font-bold">GET</span></td>
                                <td class="px-6 py-3 font-mono text-xs">/api/v2/plugins</td>
                                <td class="px-6 py-3 text-slate-500">List all plugins</td>
                            </tr>
                            <tr>
                                <td class="px-6 py-3"><span class="bg-green-100 text-green-700 px-2 py-0.5 rounded text-xs font-bold">GET</span></td>
                                <td class="px-6 py-3 font-mono text-xs">/api/v2/plugins/{id}</td>
                                <td class="px-6 py-3 text-slate-500">Show plugin details</td>
                            </tr>
                            <tr>
                                <td class="px-6 py-3"><span class="bg-blue-100 text-blue-700 px-2 py-0.5 rounded text-xs font-bold">POST</span></td>
                                <td class="px-6 py-3 font-mono text-xs">/api/v2/plugins/{id}/enable</td>
                                <td class="px-6 py-3 text-slate-500">Enable a plugin</td>
                            </tr>
                            <tr>
                                <td class="px-6 py-3"><span class="bg-blue-100 text-blue-700 px-2 py-0.5 rounded text-xs font-bold">POST</span></td>
                                <td class="px-6 py-3 font-mono text-xs">/api/v2/plugins/{id}/disable</td>
                                <td class="px-6 py-3 text-slate-500">Disable a plugin</td>
                            </tr>
                            <tr>
                                <td class="px-6 py-3"><span class="bg-blue-100 text-blue-700 px-2 py-0.5 rounded text-xs font-bold">POST</span></td>
                                <td class="px-6 py-3 font-mono text-xs">/api/v2/plugins/{id}/scan</td>
                                <td class="px-6 py-3 text-slate-500">Run a security scan</td>
                            </tr>
                            <tr>
                                <td class="px-6 py-3"><span class="bg-blue-100 text-blue-700 px-2 py-0.5 rounded text-xs font-bold">POST</span></td>
                                <td class="px-6 py-3 font-mono text-xs">/api/v2/plugins/discover</td>
                                <td class="px-6 py-3 text-slate-500">Discover new plugins</td>
                            </tr>
                            <tr>
                                <td class="px-6 py-3"><span class="bg-red-100 text-red-700 px-2 py-0.5 rounded text-xs font-bold">DELETE</span></td>
                                <td class="px-6 py-3 font-mono text-xs">/api/v2/plugins/{id}</td>
                                <td class="px-6 py-3 text-slate-500">Remove a plugin</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>

    <!-- Admin Panel CTA -->
    <section class="py-20 bg-gray-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="bg-gradient-to-r from-violet-600 to-indigo-600 rounded-2xl p-12 text-center text-white">
                <h2 class="text-3xl font-bold mb-4">Manage Plugins in the Admin Panel</h2>
                <p class="text-violet-100 text-lg mb-8 max-w-2xl mx-auto">
                    The Filament admin panel has a page for managing plugins. There you can see the installed plugins, run security scans, switch plugins on and off, and find new ones.
                </p>
                <div class="flex flex-col sm:flex-row gap-4 justify-center items-center">
                    <a href="/admin/plugin-marketplace" class="inline-flex items-center px-8 py-3 bg-white text-violet-700 font-semibold rounded-lg hover:bg-violet-50 transition">
                        <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path>
                        </svg>
                        Open Plugin Marketplace
                    </a>
                    <a href="{{ route('marketplace.index') }}" class="inline-flex items-center px-8 py-3 border border-white text-white font-semibold rounded-lg hover:bg-violet-700 transition">
                        See the public plugin list
                    </a>
                </div>
                <p class="text-violet-200 text-sm mt-4">You need an administrator account. Changing plugins while the platform runs must also be switched on, and it is on by default only in demo and development setups.</p>
            </div>
        </div>
    </section>

    <!-- Built-in Plugins -->
    <section class="py-20 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="text-3xl font-bold text-center mb-4">Built-in Plugins</h2>
            <p class="text-slate-500 text-center mb-12 max-w-2xl mx-auto">{{ config('brand.name', 'Zelta') }} comes with example plugins that show how the hooks work. You can copy them as a starting point for your own plugins. Besides the two below, there is a dashboard widget, a compliance notifier and a payment analytics plugin.</p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-8 max-w-4xl mx-auto">
                <div class="plugin-card border border-gray-200 rounded-xl p-8">
                    <div class="flex items-center gap-3 mb-4">
                        <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center">
                            <svg class="w-5 h-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-lg font-bold">Webhook Notifier</h3>
                            <span class="text-xs text-gray-500">webhook-notifier</span>
                        </div>
                    </div>
                    <p class="text-slate-500 text-sm">This plugin sends an HTTP webhook when a platform event happens. You set the target address, and each message is signed with HMAC-SHA256.</p>
                </div>
                <div class="plugin-card border border-gray-200 rounded-xl p-8">
                    <div class="flex items-center gap-3 mb-4">
                        <div class="w-10 h-10 bg-green-100 rounded-lg flex items-center justify-center">
                            <svg class="w-5 h-5 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-lg font-bold">Audit Exporter</h3>
                            <span class="text-xs text-gray-500">audit-exporter</span>
                        </div>
                    </div>
                    <p class="text-slate-500 text-sm">This plugin adds a console command that exports audit log entries to a file. You can choose JSON or CSV.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- CTA -->
    <section class="py-16 bg-fa-navy">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <h2 class="font-display text-3xl font-bold text-white mb-4">Add features with plugins</h2>
            <p class="text-slate-400 mb-8 max-w-xl mx-auto">The plugin system has 17 hooks, a sandbox and a security scanner. Together they keep plugins apart from the core platform.</p>
            <div class="flex flex-wrap justify-center gap-4">
                <a href="{{ url('/developers') }}" class="btn-primary px-8 py-4 text-lg">Developer Docs</a>
                <a href="{{ route('features.show', 'api') }}" class="btn-outline px-8 py-4 text-lg">View APIs</a>
            </div>
        </div>
    </section>

@endsection
