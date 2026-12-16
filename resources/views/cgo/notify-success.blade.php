@extends('layouts.public')

@section('title', 'Thank You - CGO Interest Registered')

@section('seo')
    @include('partials.seo', [
        'title' => 'You\'re on the list — ' . config('brand.name', 'Zelta'),
        'description' => 'Thanks for your interest in the ' . config('brand.name', 'Zelta') . ' CGO concept. We will send project updates.',
        'keywords' => config('brand.name', 'Zelta') . ', CGO, Continuous Growth Offering',
        'robots' => 'noindex, nofollow',
    ])
@endsection

@section('content')
    <x-site.hero title="You're on the List!" variant="compact">
        <p>
            Your interest in the {{ config('brand.name', 'Zelta') }} Continuous Growth Offering has been registered
        </p>
    </x-site.hero>

    <!-- Success Message Section -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="max-w-4xl">
                <!-- Confirmation Message -->
                <div class="mb-10">
                    <p class="site-lead mb-4">
                        Thank you for your interest in the {{ config('brand.name', 'Zelta') }} CGO concept.
                        One last step: confirm your email address to join the notification list.
                    </p>
                    <p class="text-slate-600">
                        We've sent a confirmation link to your inbox. Until you open it, we won't send you any updates.
                    </p>
                </div>

                <!-- What to Expect -->
                <div class="bg-slate-50 border border-slate-200 rounded-xl p-8 mb-10">
                    <h2 class="font-display text-2xl font-bold text-slate-900 mb-6 flex items-center">
                        <svg class="w-6 h-6 text-blue-600 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                        </svg>
                        What Happens Next?
                    </h2>
                    <div class="grid md:grid-cols-2 gap-6">
                        <div class="flex items-start">
                            <span class="step-num">1</span>
                            <div class="ml-4">
                                <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Email Confirmation</h3>
                                <p class="text-slate-600">Open the confirmation link in your inbox. We'll then send our welcome email with more details about the CGO concept and how it works.</p>
                            </div>
                        </div>
                        <div class="flex items-start">
                            <span class="step-num">2</span>
                            <div class="ml-4">
                                <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Progress Updates</h3>
                                <p class="text-slate-600">You'll receive notifications as the CGO programme develops and reaches key milestones.</p>
                            </div>
                        </div>
                        <div class="flex items-start">
                            <span class="step-num">3</span>
                            <div class="ml-4">
                                <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Platform Development</h3>
                                <p class="text-slate-600">Follow the open-source development of the {{ config('brand.name', 'Zelta') }} platform and contribute to the community.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- What You'll Receive -->
                <div class="card-feature !p-8 mb-10">
                    <h2 class="font-display text-2xl font-bold text-slate-900 mb-4">What You'll Receive</h2>
                    <ul class="space-y-3">
                        <li class="flex items-center text-slate-700">
                            <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Updates when the CGO concept progresses
                        </li>
                        <li class="flex items-center text-slate-700">
                            <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Platform development news and milestones
                        </li>
                        <li class="flex items-center text-slate-700">
                            <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Open-source community announcements
                        </li>
                        <li class="flex items-center text-slate-700">
                            <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Opportunities to contribute and provide feedback
                        </li>
                    </ul>
                </div>

                <!-- Action Buttons -->
                <div class="flex flex-col sm:flex-row gap-3">
                    <a href="{{ route('cgo') }}" class="btn-primary">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path>
                        </svg>
                        Back to CGO Page
                    </a>

                    @guest
                        <a href="{{ route('register') }}" class="btn-outline-dark">
                            Create Account
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8l4 4m0 0l-4 4m4-4H3"></path>
                            </svg>
                        </a>
                    @else
                        <a href="{{ route('dashboard') }}" class="btn-outline-dark">
                            Go to Dashboard
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 8l4 4m0 0l-4 4m4-4H3"></path>
                            </svg>
                        </a>
                    @endguest
                </div>

                <!-- Additional Info -->
                <div class="mt-10 pt-10 border-t border-slate-200">
                    <p class="text-sm text-slate-600">
                        Questions? Contact us at
                        <a href="mailto:{{ config('brand.support_email') }}" class="site-link">{{ config('brand.support_email') }}</a>
                    </p>
                </div>
            </div>
        </div>
    </section>
@endsection