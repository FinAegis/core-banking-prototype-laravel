{{--
    The closing call to action of a public page, as on the home page: a
    white band, the heading and a sentence on the left, the buttons on the
    right.

    <x-site.cta title="Try the platform">
        One or two sentences on what the reader can do next.
        <x-slot:actions>
            <a href="..." class="btn-primary btn-lg">Main action</a>
            <a href="..." class="btn-outline-dark btn-lg">Other action</a>
        </x-slot:actions>
        <x-slot:after>Optional small print or related links.</x-slot:after>
    </x-site.cta>
--}}
@props(['title' => null])

<section {{ $attributes->class(['site-cta py-20 lg:py-24 bg-white']) }}>
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-8">
            <div class="max-w-2xl">
                <h2 class="site-h2">{{ $title }}</h2>
                @if (trim((string) $slot) !== '')
                    <div class="mt-4 site-lead space-y-3">{{ $slot }}</div>
                @endif
            </div>
            @isset($actions)
                <div class="flex flex-col sm:flex-row gap-3 flex-shrink-0">{{ $actions }}</div>
            @endisset
        </div>
        @isset($after)
            <div class="mt-8 text-sm leading-relaxed text-slate-500">{{ $after }}</div>
        @endisset
    </div>
</section>
