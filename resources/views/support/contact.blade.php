@extends('layouts.public')

@section('title', 'Contact Us - ' . config('brand.name', 'Zelta') . ' Support')

@section('seo')
    @include('partials.seo', [
        'title' => 'Contact Us - ' . config('brand.name', 'Zelta') . ' Support',
        'description' => 'Send a question or feedback to the ' . config('brand.name', 'Zelta') . ' project team. You can also report a bug on GitHub or ask the community in GitHub Discussions.',
    ])
@endsection

@section('content')

    <x-site.hero title="Contact Us" variant="compact">
        <p>
            You can ask a question or send feedback about {{ config('brand.name', 'Zelta') }} here. Bugs and feature requests are best reported on GitHub, where other users can see them.
        </p>
    </x-site.hero>

    <!-- Contact Options -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 mb-16">
                <!-- Email Support -->
                <div>
                    <div class="icon-box mb-4">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">Email Support</h3>
                    <p class="text-slate-500 mb-2">For general questions</p>
                    <a href="mailto:{{ config('brand.support_email') }}" class="text-blue-700 hover:underline font-medium">{{ config('brand.support_email') }}</a>
                </div>
                
                <!-- GitHub Issues -->
                <div>
                    <div class="icon-box mb-4">
                        <svg class="w-8 h-8" fill="currentColor" viewBox="0 0 24 24">
                            <path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z"/>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">GitHub Issues</h3>
                    <p class="text-slate-500 mb-2">For bugs and feature requests</p>
                    <a href="{{ config('brand.github_url') }}/issues" class="text-blue-700 hover:underline font-medium">Create Issue</a>
                </div>
                
                <!-- Community Forum -->
                <div>
                    <div class="icon-box mb-4">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold mb-2">GitHub Discussions</h3>
                    <p class="text-slate-500 mb-2">For questions to the community</p>
                    <a href="{{ config('brand.github_url') }}/discussions" target="_blank" class="text-blue-700 hover:underline font-medium">Open Discussions</a>
                </div>
            </div>

            <!-- Contact Form -->
            <div class="max-w-3xl">
                @if(session('success'))
                    <div class="mb-6 bg-emerald-50 border border-emerald-200 rounded-lg p-4">
                        <p class="text-emerald-800">
                            <svg class="w-5 h-5 inline-block mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            {{ session('success') }}
                        </p>
                    </div>
                @endif

                <div class="card-feature !p-8">
                    <h2 class="font-display text-2xl font-bold text-slate-900 mb-6">Send us a message</h2>
                    
                    <form method="POST" action="{{ route('support.contact.submit') }}" class="space-y-6" enctype="multipart/form-data">
                        @csrf
                        
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <!-- Name -->
                            <div>
                                <label for="name" class="block text-sm font-medium text-slate-600 mb-2">
                                    Your Name
                                </label>
                                <input type="text" name="name" id="name" required
                                    class="w-full px-4 py-2 border border-slate-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                            </div>
                            
                            <!-- Email -->
                            <div>
                                <label for="email" class="block text-sm font-medium text-slate-600 mb-2">
                                    Email Address
                                </label>
                                <input type="email" name="email" id="email" required
                                    class="w-full px-4 py-2 border border-slate-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                            </div>
                        </div>
                        
                        <!-- Subject -->
                        <div>
                            <label for="subject" class="block text-sm font-medium text-slate-600 mb-2">
                                Subject
                            </label>
                            <select name="subject" id="subject" required
                                class="w-full px-4 py-2 border border-slate-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                                <option value="">Select a topic</option>
                                <option value="account">Account Issues</option>
                                <option value="technical">Technical Support</option>
                                <option value="gcu">GCU Demo Questions</option>
                                <option value="api">API & Integration</option>
                                <option value="compliance">Compliance & Security</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        
                        <!-- Message -->
                        <div>
                            <label for="message" class="block text-sm font-medium text-slate-600 mb-2">
                                Message
                            </label>
                            <textarea name="message" id="message" rows="6" required
                                class="w-full px-4 py-2 border border-slate-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                placeholder="Please describe your question or problem."></textarea>
                        </div>
                        
                        <!-- Priority -->
                        <div>
                            <label class="block text-sm font-medium text-slate-600 mb-2">
                                Priority Level
                            </label>
                            <div class="flex space-x-4">
                                <label class="flex items-center">
                                    <input type="radio" name="priority" value="low" class="mr-2 text-blue-600 border-slate-300 focus:ring-blue-500" checked>
                                    <span class="text-sm text-slate-500">Low</span>
                                </label>
                                <label class="flex items-center">
                                    <input type="radio" name="priority" value="medium" class="mr-2 text-blue-600 border-slate-300 focus:ring-blue-500">
                                    <span class="text-sm text-slate-500">Medium</span>
                                </label>
                                <label class="flex items-center">
                                    <input type="radio" name="priority" value="high" class="mr-2 text-blue-600 border-slate-300 focus:ring-blue-500">
                                    <span class="text-sm text-slate-500">High</span>
                                </label>
                            </div>
                            <p class="text-sm text-slate-500 mt-1">This helps us sort messages. It does not change the reply time.</p>
                        </div>
                        
                        <!-- Attachment -->
                        <div>
                            <label for="attachment" class="block text-sm font-medium text-slate-600 mb-2">
                                Attachment (optional)
                            </label>
                            <input type="file" name="attachment" id="attachment"
                                class="w-full px-4 py-2 border border-slate-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                accept=".pdf,.png,.jpg,.jpeg,.doc,.docx">
                            <p class="text-sm text-slate-500 mt-1">The file can be up to 10 megabytes. You can attach a PDF, PNG, JPG, DOC or DOCX file.</p>
                        </div>
                        
                        <p class="text-xs text-slate-500">We use these details only to answer you. Read the <a href="{{ route('legal.privacy') }}" class="underline hover:text-slate-700">privacy policy</a> to see how we store them.</p>

                        <!-- Submit Button -->
                        <div>
                            <button type="submit"
                                class="btn-primary w-full">
                                Send Message
                            </button>
                        </div>
                    </form>
                </div>
                
                <!-- Response Time Notice -->
                <div class="mt-8 bg-blue-50 border border-blue-200 rounded-lg p-4">
                    <p class="text-blue-800">
                        <svg class="w-5 h-5 inline-block mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        We read every message, but we cannot promise a reply time. For a bug, please open a GitHub issue as well.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- Open Source Section -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Open Source Project">
                {{ config('brand.name', 'Zelta') }} is open source, and anyone can take part.
            </x-site.section-head>
            
            <div class="max-w-3xl card-feature !p-8">
                <div class="grid md:grid-cols-2 gap-8">
                    <div>
                        <h3 class="font-display text-xl font-semibold mb-4">Contribute Code</h3>
                        <p class="text-slate-500 mb-4">
                            The code is on GitHub. You can review it and send a pull request with a fix or a new feature.
                        </p>
                        <a href="{{ config('brand.github_url') }}" class="text-blue-700 font-medium hover:underline">
                            View Repository →
                        </a>
                    </div>
                    
                    <div>
                        <h3 class="font-display text-xl font-semibold mb-4">Report Issues</h3>
                        <p class="text-slate-500 mb-4">
                            A GitHub issue is the place to report a bug or ask for a feature. Other users can see it and add details.
                        </p>
                        <a href="{{ config('brand.github_url') }}/issues/new" class="text-blue-700 font-medium hover:underline">
                            Create Issue →
                        </a>
                    </div>
                </div>
                
                <div class="mt-8 pt-8 border-t border-slate-200">
                    <p class="text-slate-500">
                        The code is released under the Apache 2.0 license.
                    </p>
                </div>
            </div>
        </div>
    </section>

@endsection