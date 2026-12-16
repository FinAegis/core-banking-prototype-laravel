@extends('layouts.public')

@section('title', 'Terms of Service - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Terms of Service - ' . config('brand.name', 'Zelta'),
        'description' => config('brand.name', 'Zelta') . ' terms of service. Review the terms governing your use of our platform.',
        'keywords' => config('brand.name', 'Zelta') . ' terms of service, terms and conditions, user agreement',
    ])

    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Terms of Service', 'url' => url('/terms-of-service')]
    ]" />
@endsection

@section('content')
    <x-site.hero title="Terms of Service" variant="compact">
        <x-slot:before>
            @include('partials.breadcrumb', ['items' => [['name' => 'Terms of Service', 'url' => url('/terms-of-service')]]])
        </x-slot:before>
        <p>
            The terms governing your use of the {{ config('brand.name', 'Zelta') }} platform.
        </p>
    </x-site.hero>

    <!-- Content -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <div class="prose prose-slate prose-legal prose-headings:font-bold prose-a:text-blue-600 prose-a:no-underline hover:prose-a:underline max-w-none">
                    {!! $terms !!}
                </div>
            </div>
        </div>
    </section>
@endsection
