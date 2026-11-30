@extends('layouts.public')

@section('title', 'Integration Interest Form - ' . config('brand.name'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Integration Interest Form - ' . config('brand.name'),
        'description' => 'Financial institutions can use this form to tell us they would like to integrate with the ' . config('brand.name') . ' open-source software. Sending the form does not create a partnership.',
        'keywords' => config('brand.name') . ', financial institution integration, open-source banking software',
        'canonical' => url('/financial-institutions/apply'),
    ])
@endsection

@section('content')
        <!-- Hero Section -->
        <section class="bg-fa-navy text-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-16">
                <div class="text-center">
                    <h1 class="text-4xl md:text-5xl font-bold mb-6">
                        Integration Interest Form
                    </h1>
                    <p class="text-xl text-slate-400 max-w-3xl mx-auto">
                        Use this form to tell us that your institution would like to integrate with the {{ config('brand.name') }} open-source software.
                    </p>
                </div>
            </div>
        </section>

        <!-- Requirements Section -->
        <section class="py-16 bg-white">
            <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <h2 class="font-display text-3xl font-bold text-slate-900 mb-6">What an integration usually needs</h2>
                    <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 mb-8 text-sm text-slate-600">
                        <p>FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.</p>
                        <p class="mt-2">FinAegis is a software project and does not hold any banking, e-money, payment-institution, crypto-asset service provider or token-issuer licence or authorisation. Sending this form does not create a partnership.</p>
                    </div>

                    <div class="space-y-8">
                        <!-- Technical Requirements -->
                        <div class="bg-gray-50 rounded-xl p-6">
                            <h3 class="text-xl font-semibold text-slate-900 mb-4 flex items-center">
                                <svg class="w-6 h-6 text-indigo-600 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                                </svg>
                                Technical Requirements
                            </h3>
                            <p class="text-slate-600 mb-3">The software connects to an institution through its application programming interface. That usually means the following.</p>
                            <ul class="space-y-2 text-slate-600">
                                <li class="flex items-start">
                                    <span class="text-indigo-600 mr-2">•</span>
                                    A REST API that exchanges JSON data.
                                </li>
                                <li class="flex items-start">
                                    <span class="text-indigo-600 mr-2">•</span>
                                    Transactions that are processed as they arrive.
                                </li>
                                <li class="flex items-start">
                                    <span class="text-indigo-600 mr-2">•</span>
                                    Authentication with OAuth 2.0 or a similar standard.
                                </li>
                            </ul>
                        </div>

                        <!-- Legal Requirements -->
                        <div class="bg-gray-50 rounded-xl p-6">
                            <h3 class="text-xl font-semibold text-slate-900 mb-4 flex items-center">
                                <svg class="w-6 h-6 text-indigo-600 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3"></path>
                                </svg>
                                Legal Requirements
                            </h3>
                            <p class="text-slate-600 mb-3">The institution stays responsible for its own licences and rules. It usually has the following in place.</p>
                            <ul class="space-y-2 text-slate-600">
                                <li class="flex items-start">
                                    <span class="text-indigo-600 mr-2">•</span>
                                    A licence for the services it offers in the country where it operates.
                                </li>
                                <li class="flex items-start">
                                    <span class="text-indigo-600 mr-2">•</span>
                                    Anti-money laundering and know your customer checks.
                                </li>
                                <li class="flex items-start">
                                    <span class="text-indigo-600 mr-2">•</span>
                                    Data protection that meets the European Union General Data Protection Regulation or an equivalent law.
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- Interest Form -->
                <div class="mt-16">
                    <h2 class="font-display text-3xl font-bold text-slate-900 mb-6">Tell us about your plans</h2>
                    <p class="text-lg text-slate-500 mb-8">
                        Tell us about your institution and the integration you have in mind.
                    </p>
                    @if(session('success'))
                        <div class="bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-lg mb-6">
                            {{ session('success') }}
                        </div>
                    @endif

                    @if($errors->any())
                        <div class="bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg mb-6">
                            <p class="font-semibold mb-2">Please correct the following errors:</p>
                            <ul class="list-disc list-inside">
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form action="{{ route('financial-institutions.submit') }}" method="POST" class="space-y-6">
                        @csrf
                        
                        <!-- Institution Details -->
                        <div class="bg-white border border-gray-200 rounded-xl p-6">
                            <h3 class="text-xl font-semibold text-slate-900 mb-4">Institution Details</h3>
                            
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label for="institution_name" class="block text-sm font-medium text-slate-600 mb-2">
                                        Institution Name *
                                    </label>
                                    <input type="text" id="institution_name" name="institution_name" required
                                           value="{{ old('institution_name') }}"
                                           class="w-full px-4 py-2 border {{ $errors->has('institution_name') ? 'border-red-500' : 'border-gray-300' }} rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                                    @error('institution_name')
                                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                                
                                <div>
                                    <label for="country" class="block text-sm font-medium text-slate-600 mb-2">
                                        Country of Operation *
                                    </label>
                                    <input type="text" id="country" name="country" required
                                           value="{{ old('country') }}"
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                                </div>
                                
                                <div>
                                    <label for="contact_name" class="block text-sm font-medium text-slate-600 mb-2">
                                        Contact Person *
                                    </label>
                                    <input type="text" id="contact_name" name="contact_name" required
                                           value="{{ old('contact_name') }}"
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                                </div>
                                
                                <div>
                                    <label for="contact_email" class="block text-sm font-medium text-slate-600 mb-2">
                                        Contact Email *
                                    </label>
                                    <input type="email" id="contact_email" name="contact_email" required
                                           value="{{ old('contact_email') }}"
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
                                </div>
                            </div>
                        </div>
                        <!-- Integration Details -->
                        <div class="bg-white border border-gray-200 rounded-xl p-6">
                            <h3 class="text-xl font-semibold text-slate-900 mb-4">Integration Details</h3>

                            <div class="space-y-6">
                                <div>
                                    <label for="technical_capabilities" class="block text-sm font-medium text-slate-600 mb-2">
                                        Your Systems *
                                    </label>
                                    <textarea id="technical_capabilities" name="technical_capabilities" rows="4" required
                                              placeholder="Describe the systems and the API you would connect."
                                              class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">{{ old('technical_capabilities') }}</textarea>
                                </div>

                                <div>
                                    <label for="regulatory_compliance" class="block text-sm font-medium text-slate-600 mb-2">
                                        Licences and Regulation *
                                    </label>
                                    <textarea id="regulatory_compliance" name="regulatory_compliance" rows="4" required
                                              placeholder="Tell us which licences you hold and which regulator supervises you."
                                              class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">{{ old('regulatory_compliance') }}</textarea>
                                </div>

                                <div>
                                    <label for="partnership_vision" class="block text-sm font-medium text-slate-600 mb-2">
                                        What You Would Like to Build
                                    </label>
                                    <textarea id="partnership_vision" name="partnership_vision" rows="4"
                                              placeholder="Tell us what you would like to build with the {{ config('brand.name') }} software."
                                              class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent">{{ old('partnership_vision') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Confirmation -->
                        <div class="bg-amber-50 border border-amber-200 rounded-xl p-6">
                            <div class="flex items-start">
                                <input type="checkbox" id="terms" name="terms" required
                                       class="mt-1 mr-3 h-4 w-4 text-indigo-600 border-gray-300 rounded focus:ring-indigo-500">
                                <label for="terms" class="text-sm text-slate-600">
                                    I confirm that the information is accurate. I confirm that I may send this form on behalf of the institution. Sending this form does not create a partnership or any obligation for either side.
                                </label>
                            </div>
                        </div>

                        <p class="text-xs text-slate-500">We use these details only to answer you. Read the <a href="{{ route('legal.privacy') }}" class="underline hover:text-slate-700">privacy policy</a> to see how we store them.</p>

                        <!-- Submit Button -->
                        <div class="flex justify-end">
                            <button type="submit" class="bg-indigo-600 text-white px-8 py-3 rounded-lg font-semibold hover:bg-indigo-700 transition">
                                Send the Form
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </section>
@endsection
