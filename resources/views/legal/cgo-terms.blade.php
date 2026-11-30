@extends('layouts.public')

{{-- Withdrawn 2026-11-30: /cgo/terms now answers 301 to /cgo (routes/web.php).
     The view stays only as the notice, in case an old link renders it. --}}

@section('title', 'Continuous Growth Offering terms withdrawn - ' . config('brand.name'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Continuous Growth Offering terms withdrawn - ' . config('brand.name'),
        'description' => 'The Continuous Growth Offering is a concept described on the CGO page. No contributions are accepted, so there are no terms for them.',
        'robots' => 'noindex, follow',
    ])
@endsection

@section('content')
    <section class="py-20">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            <h1 class="text-3xl font-bold text-gray-900 mb-6">These terms have been withdrawn</h1>
            <p class="text-lg text-gray-700 mb-6">
                The Continuous Growth Offering is a concept described on the CGO page.
                No contributions are accepted, so there are no terms for them.
            </p>
            <a href="{{ route('cgo') }}" class="text-indigo-600 hover:text-indigo-800 font-semibold">Read about the concept on the CGO page</a>
        </div>
    </section>
@endsection
