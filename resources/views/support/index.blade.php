@extends('layouts.public')

@section('title', 'Support Center - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Support Center - ' . config('brand.name', 'Zelta'),
        'description' => 'Get help with ' . config('brand.name', 'Zelta') . ', the open-source core banking platform. Read the guides and the frequently asked questions, ask the community on GitHub or send us a message.',
        'keywords' => config('brand.name', 'Zelta') . ' support, help center, documentation, guides, FAQ',
    ])
@endsection

@section('content')

        <x-site.hero title="Support Center">
            <p>
                This page shows where to get help with {{ config('brand.name', 'Zelta') }}. You can read the guides, ask the community on GitHub or send us a message.
            </p>
            <p>Help comes from the community on GitHub.</p>
        </x-site.hero>

        <!-- Quick Help Section -->
        <section class="site-section bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <x-site.section-head title="How Can We Help?">
                    Pick the option that fits your question.
                </x-site.section-head>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                    <!-- Documentation -->
                    <a href="{{ route('support.guides') }}" class="card-feature">
                        <div class="icon-box mb-6">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Documentation & Guides</h3>
                        <p class="text-slate-500 mb-4">
                            The guides explain how to install, run and extend the platform.
                        </p>
                        <span class="text-blue-700 font-semibold">Browse Guides →</span>
                    </a>

                    <!-- FAQ -->
                    <a href="{{ route('support.faq') }}" class="card-feature">
                        <div class="icon-box mb-6">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Frequently Asked Questions</h3>
                        <p class="text-slate-500 mb-4">
                            The answers cover common questions about {{ config('brand.name', 'Zelta') }} and the GCU demo.
                        </p>
                        <span class="text-blue-700 font-semibold">View FAQ →</span>
                    </a>

                    <!-- Contact -->
                    <a href="{{ route('support.contact') }}" class="card-feature">
                        <div class="icon-box mb-6">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Contact Support</h3>
                        <p class="text-slate-500 mb-4">
                            The contact form sends your question or feedback to the project team.
                        </p>
                        <span class="text-blue-700 font-semibold">Contact Us →</span>
                    </a>
                </div>
            </div>
        </section>

        <!-- Community Support -->
        <section class="site-section bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="grid lg:grid-cols-2 gap-12 items-center">
                    <div>
                        <h2 class="site-h2 mb-6">Community Support</h2>
                        <p class="site-lead mb-8">
                            The project is open source, and most help happens on GitHub. You can ask questions there, report problems and send code.
                        </p>
                        
                        <div class="space-y-4">
                            <div class="flex items-start">
                                <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <div>
                                    <h4 class="font-semibold text-slate-900">GitHub Discussions</h4>
                                    <p class="text-slate-500">You can ask questions and share ideas with other users.</p>
                                </div>
                            </div>
                            
                            <div class="flex items-start">
                                <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <div>
                                    <h4 class="font-semibold text-slate-900">Issue Tracker</h4>
                                    <p class="text-slate-500">You can report bugs and ask for new features.</p>
                                </div>
                            </div>
                            
                            <div class="flex items-start">
                                <svg class="w-6 h-6 text-blue-600 mr-3 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <div>
                                    <h4 class="font-semibold text-slate-900">Code Contributions</h4>
                                    <p class="text-slate-500">You can improve the platform by sending a pull request.</p>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mt-8">
                            <a href="{{ config('brand.github_url') }}/discussions" class="inline-flex items-center text-blue-700 font-semibold hover:underline">
                                Join the Community
                                <svg class="w-5 h-5 ml-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                </svg>
                            </a>
                        </div>
                    </div>
                    
                    <div class="card-feature !p-8">
                        <div>
                            <div class="icon-box mb-6">
                                <svg class="w-10 h-10" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z"/>
                                </svg>
                            </div>
                            <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">Open Source Project</h3>
                            <p class="text-slate-500 mb-6">
                                {{ config('brand.name', 'Zelta') }} is open source under the Apache 2.0 license. The code, the issues and the discussions are on GitHub.
                            </p>
                            <a href="{{ config('brand.github_url') }}" class="btn-secondary">
                                View on GitHub
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Development Notice -->
        <section class="py-12 bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="notice-demo !p-6 max-w-4xl" role="note">
                    <div class="flex items-center mb-3">
                        <svg class="w-6 h-6 text-amber-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <h3 class="font-display text-xl font-bold text-slate-900">Active Development</h3>
                    </div>
                    <p class="text-base">
                        {{ config('brand.name', 'Zelta') }} is under active development, and features change between releases. The current version is v7.20.14. Your feedback tells us what to fix and build next.
                    </p>
                </div>
            </div>
        </section>

        <!-- Developer Resources -->
        <section class="site-section bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <x-site.section-head title="Developer Resources">
                    These pages help you build on {{ config('brand.name', 'Zelta') }}.
                </x-site.section-head>
                
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                    <a href="{{ route('developers') }}" class="card-feature p-6">
                        <div class="icon-box mb-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                            </svg>
                        </div>
                        <h3 class="font-display font-semibold text-slate-900">API Docs</h3>
                        <p class="text-sm text-slate-500 mt-1">REST API reference</p>
                    </a>
                    
                    <a href="{{ route('developers.show', 'examples') }}" class="card-feature p-6">
                        <div class="icon-box mb-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>
                            </svg>
                        </div>
                        <h3 class="font-display font-semibold text-slate-900">Examples</h3>
                        <p class="text-sm text-slate-500 mt-1">Code samples</p>
                    </a>
                    
                    <a href="{{ route('developers.show', 'postman') }}" class="card-feature p-6">
                        <div class="icon-box mb-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"></path>
                            </svg>
                        </div>
                        <h3 class="font-display font-semibold text-slate-900">Postman</h3>
                        <p class="text-sm text-slate-500 mt-1">Collection download</p>
                    </a>
                    
                    <a href="{{ config('brand.github_url') }}" class="card-feature p-6">
                        <div class="icon-box mb-4">
                            <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z"/>
                            </svg>
                        </div>
                        <h3 class="font-display font-semibold text-slate-900">GitHub</h3>
                        <p class="text-sm text-slate-500 mt-1">Source code</p>
                    </a>
                </div>
            </div>
        </section>

        <x-site.cta title="Still Need Help?">
            Send us a message through the contact form, or read the frequently asked questions first.
            <x-slot:actions>
                <a href="{{ route('support.contact') }}" class="btn-primary btn-lg">
                    Contact Support
                </a>
                <a href="{{ route('support.faq') }}" class="btn-outline-dark btn-lg">
                    Browse FAQ
                </a>
            </x-slot:actions>
        </x-site.cta>
@endsection