@extends('layouts.public')

@section('title', 'Privacy Policy - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Privacy Policy - ' . config('brand.name', 'Zelta'),
        'description' => config('brand.name', 'Zelta') . ' privacy policy. Learn how we collect, use, and protect your personal data.',
        'keywords' => config('brand.name', 'Zelta') . ' privacy policy, data protection, GDPR, personal data',
    ])

    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Privacy Policy', 'url' => url('/privacy-policy')]
    ]" />
@endsection

@section('content')
    <x-site.hero title="Privacy Policy" variant="compact">
        <x-slot:before>
            @include('partials.breadcrumb', ['items' => [['name' => 'Privacy Policy', 'url' => url('/privacy-policy')]]])
        </x-slot:before>
        <p>
            How we collect, use, and protect your personal data.
        </p>
    </x-site.hero>

    <!-- Content -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <div class="prose prose-slate prose-legal prose-headings:font-bold prose-a:text-blue-600 prose-a:no-underline hover:prose-a:underline max-w-none">
                    {!! $policy !!}
                </div>
            </div>
        </div>
    </section>
@endsection
