@extends('layouts.public')

@php $brand = config('brand.name', 'Zelta'); @endphp

@section('title', ($plugin->display_name ?? $plugin->name) . ' - Plugin Marketplace - ' . $brand)

@section('seo')
    @include('partials.seo', [
        'title' => ($plugin->display_name ?? $plugin->name) . ' - ' . $brand . ' Plugin',
        'description' => $plugin->description ?? $brand . ' plugin by ' . $plugin->vendor,
        'keywords' => $brand . ', plugin, ' . $plugin->name . ', ' . $plugin->vendor,
    ])
@endsection

@push('styles')
<link href="https://fonts.bunny.net/css?family=fira-code:400,500&display=swap" rel="stylesheet" />
<style>
    .code-font { font-family: 'Fira Code', monospace; }
    .status-active { background: #dcfce7; color: #166534; }
    .status-inactive { background: #f1f5f9; color: #475569; }
    .status-failed { background: #fee2e2; color: #991b1b; }
    /* The byline keeps its markup; on the navy hero its name reads in white */
    .site-hero .plugin-byline .text-slate-700 { color: #fff; }
</style>
@endpush

@section('content')

<x-site.hero :title="$plugin->display_name ?? $plugin->name" variant="compact">
    <x-slot:before>
        <nav class="flex items-center gap-2 text-sm text-slate-400" aria-label="Breadcrumb">
            <a href="{{ route('marketplace.index') }}" class="hover:text-white">Marketplace</a>
            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            <span class="text-slate-300">{{ $plugin->display_name ?? $plugin->name }}</span>
        </nav>
        <div class="icon-box font-display font-bold text-sm mt-6">
            {{ strtoupper(substr($plugin->name, 0, 2)) }}
        </div>
    </x-slot:before>
    <div class="flex flex-wrap items-center gap-2 mb-4">
        <span class="text-sm px-2.5 py-0.5 rounded-full font-medium status-{{ $plugin->status }}">
            {{ ucfirst($plugin->status) }}
        </span>
        @if($plugin->is_system)
        <span class="text-xs px-2 py-0.5 rounded-full bg-blue-100 text-blue-700 font-medium">System</span>
        @endif
    </div>
    <p class="plugin-byline">
        by <span class="font-medium text-slate-700">{{ $plugin->author ?: $plugin->vendor }}</span>
        &middot; v{{ $plugin->version }}
        @if($plugin->license)
        &middot; {{ $plugin->license }}
        @endif
    </p>
    <p>{{ $plugin->description ?? 'No description available.' }}</p>
</x-site.hero>

<!-- Details Grid -->
<section class="site-section bg-slate-50 border-y border-slate-200">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">

            <!-- Info -->
            <div class="card-feature p-6 md:col-span-2">
                <h2 class="font-display font-semibold text-lg mb-4">Plugin Information</h2>
                <dl class="grid grid-cols-2 gap-x-6 gap-y-3 text-sm">
                    <div>
                        <dt class="text-slate-500">Vendor</dt>
                        <dd class="font-medium code-font">{{ $plugin->vendor }}</dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Name</dt>
                        <dd class="font-medium code-font">{{ $plugin->getFullName() }}</dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Version</dt>
                        <dd class="font-medium">{{ $plugin->version }}</dd>
                    </div>
                    <div>
                        <dt class="text-slate-500">Entry Point</dt>
                        <dd class="font-medium code-font text-xs">{{ $plugin->entry_point ?? 'ServiceProvider' }}</dd>
                    </div>
                    @if($plugin->author)
                    <div>
                        <dt class="text-slate-500">Author</dt>
                        <dd class="font-medium">{{ $plugin->author }}</dd>
                    </div>
                    @endif
                    @if($plugin->homepage && str_starts_with($plugin->homepage, 'https://'))
                    <div>
                        <dt class="text-slate-500">Homepage</dt>
                        <dd><a href="{{ $plugin->homepage }}" class="text-blue-700 hover:underline text-xs break-all" target="_blank" rel="noopener noreferrer">{{ $plugin->homepage }}</a></dd>
                    </div>
                    @endif
                    <div>
                        <dt class="text-slate-500">Installed</dt>
                        <dd class="font-medium">{{ $plugin->installed_at?->format('M j, Y') ?? 'Not installed' }}</dd>
                    </div>
                    @if($plugin->activated_at)
                    <div>
                        <dt class="text-slate-500">Last Activated</dt>
                        <dd class="font-medium">{{ $plugin->activated_at->format('M j, Y') }}</dd>
                    </div>
                    @endif
                </dl>
            </div>

            <!-- Install -->
            <div class="card-feature p-6">
                <h2 class="font-display font-semibold text-lg mb-4">Version & Install</h2>
                <div class="mb-4 text-sm space-y-2">
                    <div class="flex justify-between"><span class="text-slate-500">Current</span><span class="font-mono font-medium">v{{ $plugin->version }}</span></div>
                    @if($plugin->last_updated_at)
                    <div class="flex justify-between"><span class="text-slate-500">Updated</span><span>{{ $plugin->last_updated_at->diffForHumans() }}</span></div>
                    @endif
                </div>
                <div class="bg-slate-900 rounded-xl p-4 text-xs text-green-400 overflow-x-auto code-font">
                    <div class="text-slate-400"># Install</div>
                    <div>php artisan plugin:install \</div>
                    <div class="pl-4">plugins/{{ $plugin->vendor }}/{{ $plugin->name }}</div>
                    <div class="mt-2 text-slate-400"># Enable</div>
                    <div>php artisan plugin:enable \</div>
                    <div class="pl-4">{{ $plugin->vendor }}/{{ $plugin->name }}</div>
                </div>
            </div>
        </div>

        <!-- Permissions -->
        @if($plugin->permissions && count($plugin->permissions) > 0)
        <div class="card-feature p-6 mt-6">
            <h2 class="font-display font-semibold text-lg mb-4">Required Permissions</h2>
            <div class="flex flex-wrap gap-2">
                @foreach($plugin->permissions as $perm)
                <span class="text-sm bg-slate-100 text-slate-700 px-3 py-1 rounded-lg code-font">{{ $perm }}</span>
                @endforeach
            </div>
        </div>
        @endif

        <!-- Dependencies -->
        @if($plugin->dependencies && count($plugin->dependencies) > 0)
        <div class="card-feature p-6 mt-6">
            <h2 class="font-display font-semibold text-lg mb-4">Dependencies</h2>
            <div class="space-y-2">
                @foreach($plugin->dependencies as $dep => $constraint)
                <div class="flex items-center gap-3 text-sm">
                    <code class="code-font bg-slate-100 px-2 py-0.5 rounded">{{ $dep }}</code>
                    <span class="text-slate-500">{{ $constraint }}</span>
                </div>
                @endforeach
            </div>
        </div>
        @endif
        <!-- Security Reviews -->
        @if($plugin->reviews && $plugin->reviews->count() > 0)
        <div class="card-feature p-6 mt-6">
            <h2 class="font-display font-semibold text-lg mb-4">Security Reviews</h2>
            <div class="space-y-4">
                @foreach($plugin->reviews()->latest('reviewed_at')->take(5)->get() as $review)
                <div class="flex items-start gap-4 border-b border-slate-100 pb-4 last:border-0 last:pb-0">
                    <div class="flex-shrink-0">
                        @if($review->isApproved())
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800">Approved</span>
                        @elseif($review->isRejected())
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800">Rejected</span>
                        @else
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">Pending</span>
                        @endif
                    </div>
                    <div class="flex-1">
                        @if($review->security_score)
                        <div class="text-sm text-slate-600 mb-1">Security Score: <span class="font-semibold">{{ $review->security_score }}/100</span></div>
                        @endif
                        @if($review->notes)
                        <p class="text-sm text-slate-600">{{ $review->notes }}</p>
                        @endif
                        @if($review->reviewed_at)
                        <p class="text-xs text-slate-400 mt-1">{{ $review->reviewed_at->format('M j, Y') }}</p>
                        @endif
                    </div>
                </div>
                @endforeach
            </div>
        </div>
        @endif
    </div>
</section>

<!-- Back -->
<section class="bg-white py-8">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <a href="{{ route('marketplace.index') }}" class="inline-flex items-center gap-2 text-blue-700 hover:underline font-medium">
            <svg class="w-4 h-4 rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            Back to Marketplace
        </a>
    </div>
</section>

@endsection
