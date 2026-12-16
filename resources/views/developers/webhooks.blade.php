@extends('layouts.public')

@section('title', 'Webhooks - ' . config('brand.name', 'Zelta') . ' Developer Documentation')

@section('seo')
    @include('partials.seo', [
        'title' => 'Webhooks - ' . config('brand.name', 'Zelta') . ' Developer Documentation',
        'description' => config('brand.name', 'Zelta') . ' webhooks send an HTTP POST request to your server when an event happens. Events cover accounts, transactions, transfers and exchange rates.',
        'keywords' => config('brand.name', 'Zelta') . ', webhooks, real-time, notifications, API, events',
    ])
@endsection

@push('styles')
<link href="https://fonts.bunny.net/css?family=fira-code:400,500&display=swap" rel="stylesheet" />
<style>
    .code-font {
        font-family: 'Fira Code', monospace;
    }
    .code-block {
                font-family: 'Fira Code', monospace;
                font-size: 0.875rem;
                line-height: 1.5;
                overflow-x: auto;
                white-space: pre;
            }
        </style>
@endpush

@section('content')

        <x-site.hero title="Webhooks" variant="compact">
            <x-slot:before>
                <p class="text-sm text-slate-400">Event notifications</p>
            </x-slot:before>
            <p>
                A webhook sends a notification to your server when something happens on the platform. Your application learns about account, transaction and transfer events without asking for them.
            </p>
        </x-site.hero>

        <!-- How It Works Section -->
        <section class="site-section-dense bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-16">
                    <h2 class="site-h2 mb-4">How Webhooks Work</h2>
                    <p class="site-lead max-w-3xl">
                        The platform sends an HTTP POST request to your address for each event you subscribe to. Only platform administrators can set up webhooks, because a webhook receives every subscribed event on the platform.
                    </p>
                </div>

                <!-- Flow Diagram -->
                <div class="mb-16">
                    <div class="grid md:grid-cols-4 gap-8">
                        @php
                            $steps = [
                                ['icon' => 'M13 10V3L4 14h7v7l9-11h-7z', 'color' => 'yellow', 'title' => 'An Event Happens', 'description' => 'For example, a transfer completes or an account is frozen.'],
                                ['icon' => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z', 'color' => 'orange', 'title' => 'Delivery Is Queued', 'description' => 'The platform puts the notification in a queue.'],
                                ['icon' => 'M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z', 'color' => 'red', 'title' => 'POST Request Sent', 'description' => 'The platform sends the event to your HTTPS address.'],
                                ['icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z', 'color' => 'green', 'title' => 'You Respond', 'description' => 'Your server processes the event and returns 200 OK.']
                            ];
                        @endphp

                        @foreach($steps as $index => $step)
                        <div class="card-feature p-6">
                            <div class="icon-box">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $step['icon'] }}"></path>
                                </svg>
                            </div>
                            <h3 class="font-display text-lg font-semibold mt-4 mb-2">{{ $step['title'] }}</h3>
                            <p class="text-slate-500 text-sm">{{ $step['description'] }}</p>
                        </div>
                        @endforeach
                    </div>
                </div>

                <!-- Quick Setup -->
                <div class="bg-slate-50 rounded-xl border border-slate-200 p-8">
                    <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">Quick Setup</h3>
                    <x-code-block language="bash">
curl -X POST {{ config('app.url') }}/api/v2/webhooks \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"url": "https://yourapp.com/webhooks", "events": ["account.created", "transfer.completed"]}'
                </x-code-block>
                </div>
            </div>
        </section>

        <!-- Event Types -->
        <section class="site-section-dense bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-16">
                    <h2 class="site-h2 mb-4">Available Events</h2>
                    <p class="site-lead max-w-3xl">You choose the events a webhook receives. The API returns the current list at <code class="code-font text-base">GET /api/v2/webhooks/events</code>.</p>
                </div>

                <div class="grid lg:grid-cols-2 gap-8">
                    @php
                        $eventCategories = [
                            [
                                'title' => 'Account Events',
                                'icon' => 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z',
                                'color' => 'blue',
                                'events' => [
                                    ['name' => 'account.created', 'desc' => 'An account was opened'],
                                    ['name' => 'account.updated', 'desc' => 'Account details changed'],
                                    ['name' => 'account.frozen', 'desc' => 'An account was frozen'],
                                    ['name' => 'account.unfrozen', 'desc' => 'An account was unfrozen'],
                                    ['name' => 'account.closed', 'desc' => 'An account was closed']
                                ]
                            ],
                            [
                                'title' => 'Transaction Events',
                                'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2',
                                'color' => 'purple',
                                'events' => [
                                    ['name' => 'transaction.created', 'desc' => 'A transaction was recorded'],
                                    ['name' => 'transaction.completed', 'desc' => 'A transaction finished'],
                                    ['name' => 'transaction.failed', 'desc' => 'A transaction failed'],
                                    ['name' => 'transaction.reversed', 'desc' => 'A transaction was reversed']
                                ]
                            ],
                            [
                                'title' => 'Transfer Events',
                                'icon' => 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4',
                                'color' => 'green',
                                'events' => [
                                    ['name' => 'transfer.initiated', 'desc' => 'A transfer started'],
                                    ['name' => 'transfer.completed', 'desc' => 'A transfer finished'],
                                    ['name' => 'transfer.failed', 'desc' => 'A transfer failed']
                                ]
                            ],
                            [
                                'title' => 'Exchange Rate Events',
                                'icon' => 'M13 7h8m0 0v8m0-8l-8 8-4-4-6 6',
                                'color' => 'emerald',
                                'events' => [
                                    ['name' => 'rate.updated', 'desc' => 'An exchange rate changed'],
                                    ['name' => 'rate.stale', 'desc' => 'An exchange rate is out of date']
                                ]
                            ],
                            [
                                'title' => 'GCU Demo Basket Events',
                                'icon' => 'M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1',
                                'color' => 'cyan',
                                'events' => [
                                    ['name' => 'basket.created', 'desc' => 'A demo basket was created'],
                                    ['name' => 'basket.rebalanced', 'desc' => 'A demo basket was rebalanced in the simulation'],
                                    ['name' => 'basket.decomposed', 'desc' => 'A demo basket was split into its parts']
                                ]
                            ],
                            [
                                'title' => 'Governance Demo Events',
                                'icon' => 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z',
                                'color' => 'rose',
                                'events' => [
                                    ['name' => 'poll.created', 'desc' => 'A poll was created'],
                                    ['name' => 'poll.activated', 'desc' => 'A poll opened for votes'],
                                    ['name' => 'poll.completed', 'desc' => 'A poll closed'],
                                    ['name' => 'vote.cast', 'desc' => 'A simulated vote was cast']
                                ]
                            ]
                        ];
                    @endphp

                    @foreach($eventCategories as $category)
                    <div class="card-elevated overflow-hidden">
                        <div class="border-b border-slate-200 p-6">
                            <div class="flex items-center space-x-3">
                                <div class="icon-box">
                                    <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $category['icon'] }}"></path>
                                    </svg>
                                </div>
                                <h3 class="font-display text-xl font-semibold text-slate-900">{{ $category['title'] }}</h3>
                            </div>
                        </div>
                        <div class="p-6">
                            <div class="space-y-3">
                                @foreach($category['events'] as $event)
                                <div class="flex items-center justify-between p-3 rounded-lg">
                                    <code class="code-font text-sm bg-slate-100 px-3 py-1 rounded text-slate-800">{{ $event['name'] }}</code>
                                    <span class="text-sm text-slate-500">{{ $event['desc'] }}</span>
                                </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    @endforeach
                </div>
            </div>
        </section>

        <!-- Implementation Guide -->
        <section class="site-section-dense bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div>
                    <h2 class="site-h2 mb-4">Implementation Guide</h2>
                    <p class="site-lead max-w-3xl mb-8">Each delivery is signed. The <code class="code-font text-base">X-Webhook-Signature</code> header holds an HMAC SHA-256 signature of the raw body, made with the webhook's secret. Its value has the form <code class="code-font text-base">sha256=&lt;hex&gt;</code>. A failed delivery is retried after 1, 5 and 15 minutes.</p>
                    <div class="card-feature !p-8 max-w-3xl">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">Code Examples</h3>
                        <p class="text-slate-500 mb-6">The examples page shows how to receive a webhook. It covers signature checks, error handling and safe handling of repeated deliveries.</p>
                        <a href="{{ route('developers.show', 'examples') }}#webhooks" class="btn-primary">
                            View Webhook Examples
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"></path>
                            </svg>
                        </a>
                    </div>
                </div>
            </div>
        </section>



        <x-site.cta title="Set up a webhook">
            The API reference describes every webhook endpoint and field.
            <x-slot:actions>
                <a href="{{ route('developers') }}" class="btn-primary btn-lg">
                    View Documentation
                </a>
                <a href="{{ route('developers.show', 'api-docs') }}" class="btn-outline-dark btn-lg">
                    API Reference
                </a>
            </x-slot:actions>
        </x-site.cta>
@endsection

@push('scripts')
<script>
function copyCode(button) {
    const codeBlock = button.parentElement.querySelector('code');
    const text = codeBlock.textContent;
    
    navigator.clipboard.writeText(text).then(() => {
        const originalHTML = button.innerHTML;
        button.innerHTML = '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
        button.classList.add('text-green-400');
        
        setTimeout(() => {
            button.innerHTML = originalHTML;
            button.classList.remove('text-green-400');
        }, 2000);
    });
}
</script>
@endpush