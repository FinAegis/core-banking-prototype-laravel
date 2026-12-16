@extends('layouts.public')

@php $brand = config('brand.name', 'Zelta'); @endphp

@section('title', 'Plugin Marketplace - ' . $brand)

@section('seo')
    @include('partials.seo', [
        'title' => 'Plugin Marketplace - ' . $brand,
        'description' => 'The plugin marketplace lists the plugins for the ' . $brand . ' platform. Each plugin adds a feature without changing the core code.',
        'keywords' => $brand . ', plugin marketplace, extensions, banking plugins, DeFi plugins, compliance plugins',
    ])
@endsection

@push('styles')
<style>
    .status-active { background: #dcfce7; color: #166534; }
    .status-inactive { background: #f1f5f9; color: #475569; }
    .status-failed { background: #fee2e2; color: #991b1b; }
</style>
@endpush

@section('content')

<x-site.hero title="Plugin Marketplace">
    <p>
        Plugins add features to {{ $brand }} without changing its core code. The plugins listed here are examples that ship with the source code.
    </p>
    <x-slot:aside>
        <!-- Stats -->
        <div class="card-dark p-6 grid grid-cols-3 gap-6">
            <div>
                <div class="font-display text-3xl font-bold text-white">{{ $stats['total'] }}</div>
                <div class="text-sm text-slate-400">Plugins</div>
            </div>
            <div>
                <div class="font-display text-3xl font-bold text-white">{{ $stats['active'] }}</div>
                <div class="text-sm text-slate-400">Active</div>
            </div>
            <div>
                <div class="font-display text-3xl font-bold text-white">{{ $stats['vendors'] }}</div>
                <div class="text-sm text-slate-400">Vendors</div>
            </div>
        </div>
    </x-slot:aside>
</x-site.hero>

<!-- Search & Filters -->
<section class="bg-white border-b border-slate-200 sticky top-0 z-10">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-4">
        <form method="GET" action="{{ route('marketplace.index') }}" class="flex flex-col sm:flex-row gap-3">
            <!-- Search -->
            <div class="flex-1 relative">
                <label for="search-plugins" class="sr-only">Search plugins</label>
                <input type="text" id="search-plugins" name="search" value="{{ request('search') }}"
                       placeholder="Search plugins..."
                       class="w-full pl-10 pr-4 py-2.5 rounded-lg border border-slate-300 focus:border-blue-500 focus:ring-2 focus:ring-blue-500 text-sm">
                <svg class="absolute left-3 top-3 w-4 h-4 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                </svg>
            </div>

            <!-- Vendor filter -->
            <label for="filter-vendor" class="sr-only">Filter by vendor</label>
            <select id="filter-vendor" name="vendor" class="px-4 py-2.5 rounded-lg border border-slate-300 text-sm bg-white focus:border-blue-500 focus:ring-2 focus:ring-blue-500">
                <option value="">All Vendors</option>
                @foreach($vendors as $v)
                <option value="{{ $v }}" {{ request('vendor') === $v ? 'selected' : '' }}>{{ $v }}</option>
                @endforeach
            </select>

            <!-- Status filter -->
            <label for="filter-status" class="sr-only">Filter by status</label>
            <select id="filter-status" name="status" class="px-4 py-2.5 rounded-lg border border-slate-300 text-sm bg-white focus:border-blue-500 focus:ring-2 focus:ring-blue-500">
                <option value="">All Status</option>
                <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Active</option>
                <option value="inactive" {{ request('status') === 'inactive' ? 'selected' : '' }}>Inactive</option>
            </select>

            <button type="submit" class="btn-primary text-sm">
                Search
            </button>

            @if(request()->hasAny(['search', 'vendor', 'status']))
            <a href="{{ route('marketplace.index') }}" class="px-4 py-2.5 text-slate-600 text-sm hover:text-slate-800">Clear</a>
            @endif
        </form>
    </div>
</section>

<!-- Plugin Grid -->
<section class="site-section bg-slate-50 border-y border-slate-200">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">

        @if($plugins->isEmpty() && request()->hasAny(['search', 'vendor', 'status']))
        <div class="text-center py-20">
            <svg class="mx-auto w-16 h-16 text-slate-400 mb-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
            </svg>
            <h3 class="font-display text-lg font-semibold text-slate-600 mb-1">No plugins found</h3>
            <p class="text-sm text-slate-500">Try a different search or filter.</p>
        </div>
        @elseif($plugins->isEmpty())
        <div class="text-center py-20 max-w-xl mx-auto" data-testid="marketplace-empty">
            <svg class="mx-auto w-16 h-16 text-slate-400 mb-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
            </svg>
            <h3 class="font-display text-lg font-semibold text-slate-700 mb-2">No plugins are listed yet</h3>
            <p class="text-sm text-slate-600 mb-2">This server has no plugins in its catalog.</p>
            <p class="text-sm text-slate-600 mb-2">A plugin lives in the <code class="bg-white px-1 rounded border border-slate-200">plugins</code> folder of the source code. You can start one with <code class="bg-white px-1 rounded border border-slate-200">php artisan plugin:create my-vendor my-plugin</code>.</p>
            <p class="text-sm text-slate-600 mb-6">To share a plugin with others, open a pull request on GitHub.</p>
            <div class="flex flex-col sm:flex-row justify-center gap-3">
                <a href="{{ route('developers.show', 'plugins') }}" class="btn-primary text-sm">Plugin Development Guide</a>
                <a href="https://github.com/FinAegis/core-banking-prototype-laravel" target="_blank" rel="noopener noreferrer" class="btn-outline-dark text-sm">Open the repository on GitHub</a>
            </div>
        </div>
        @else
        <p class="text-sm text-slate-600 mb-6">An inactive plugin is installed but switched off. An administrator can switch it on in the admin panel or with <code class="bg-white px-1 rounded border border-slate-200">php artisan plugin:enable</code>.</p>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
            @foreach($plugins as $plugin)
            <a href="{{ route('marketplace.show', ['vendor' => $plugin->vendor, 'name' => $plugin->name]) }}"
               class="card-feature !p-6 block">

                <!-- Header -->
                <div class="flex items-start justify-between mb-3">
                    <div class="flex items-center gap-3">
                        <div class="icon-box font-display font-bold text-sm">
                            {{ strtoupper(substr($plugin->name, 0, 2)) }}
                        </div>
                        <div>
                            <h3 class="font-display font-semibold text-slate-900">{{ $plugin->display_name ?? $plugin->name }}</h3>
                            <p class="text-xs text-slate-500 font-mono">{{ $plugin->getFullName() }}</p>
                        </div>
                    </div>
                    <span class="text-xs px-2 py-0.5 rounded-full font-medium status-{{ $plugin->status }}">
                        {{ ucfirst($plugin->status) }}
                    </span>
                </div>

                <!-- Description -->
                <p class="text-sm text-slate-600 mb-4 line-clamp-2">{{ $plugin->description ?? 'No description available.' }}</p>

                <!-- Footer -->
                <div class="flex items-center justify-between text-xs text-slate-500">
                    <span>v{{ $plugin->version }}</span>
                    <span>{{ $plugin->license ?? 'Apache-2.0' }}</span>
                    @if($plugin->author)
                    <span>by {{ $plugin->author }}</span>
                    @endif
                </div>

                <!-- Permissions -->
                @if($plugin->permissions && count($plugin->permissions) > 0)
                <div class="mt-3 flex flex-wrap gap-1">
                    @foreach(array_slice($plugin->permissions, 0, 3) as $perm)
                    <span class="text-[10px] bg-slate-100 text-slate-600 px-1.5 py-0.5 rounded">{{ $perm }}</span>
                    @endforeach
                    @if(count($plugin->permissions) > 3)
                    <span class="text-[10px] text-slate-500">+{{ count($plugin->permissions) - 3 }} more</span>
                    @endif
                </div>
                @endif
            </a>
            @endforeach
        </div>

        <!-- Pagination -->
        <div class="mt-8">
            {{ $plugins->links() }}
        </div>
        @endif
    </div>
</section>

<x-site.cta title="Build Your Own Plugin">
    A plugin can listen to 17 hook points. Five of them are fired today. A plugin can ask for 12 kinds of permission, and it runs in a sandbox. A security scanner can check its code.
    <x-slot:actions>
        <a href="{{ route('developers.show', 'plugins') }}" class="btn-primary btn-lg">
            Plugin Development Guide
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </a>
    </x-slot:actions>
</x-site.cta>

@endsection
