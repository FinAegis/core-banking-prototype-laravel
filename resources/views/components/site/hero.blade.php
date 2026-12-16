{{--
    The one hero of the public pages, in the style of the home page: navy,
    left-aligned, no pattern, no glow and no icon above the heading.

    <x-site.hero title="Page heading">
        <p>What the page is about, in one or two sentences.</p>
        <x-slot:actions>
            <a href="..." class="btn-primary btn-lg">Main action</a>
            <a href="..." class="btn-outline btn-lg">Other action</a>
        </x-slot:actions>
    </x-site.hero>

    Props
      title    the text of the page's only h1. Write a plain "&", not "&amp;".
      variant  "default" for product and feature pages, "compact" for
               reference, documentation, form and legal pages.

    Slots (all optional)
      default  the lead: one or two <p> elements.
      before   a breadcrumb or one short line above the heading.
      actions  buttons: btn-primary btn-lg, then btn-outline btn-lg.
      note     a disclaimer or notice under the buttons (use .notice-demo).
      aside    a right-hand column for something concrete, such as a code
               sample, a small table or a form. Leave it out for text only.
--}}
@props(['title' => null, 'variant' => 'default'])

@php
    $compact = $variant === 'compact';
    $hasAside = isset($aside) && trim((string) $aside) !== '';
@endphp

<section {{ $attributes->class(['site-hero', 'site-hero-compact' => $compact]) }}>
    <div @class([
        'max-w-7xl mx-auto px-4 sm:px-6 lg:px-8',
        'pt-16 pb-20 lg:pt-24 lg:pb-28' => ! $compact,
        'pt-12 pb-14 lg:pt-16 lg:pb-20' => $compact,
    ])>
        <div @class(['grid lg:grid-cols-12 gap-12 lg:gap-12 items-center' => $hasAside])>
            <div @class(['lg:col-span-7' => $hasAside, 'max-w-3xl' => ! $hasAside])>
                @isset($before)
                    <div class="mb-6">{{ $before }}</div>
                @endisset

                <h1 class="{{ $compact ? 'site-h1-compact' : 'site-h1' }}">{{ $title }}</h1>

                @if (trim((string) $slot) !== '')
                    <div class="site-hero-lead mt-6 max-w-2xl">{{ $slot }}</div>
                @endif

                @isset($actions)
                    <div class="mt-9 flex flex-col sm:flex-row sm:flex-wrap gap-3">{{ $actions }}</div>
                @endisset

                @isset($note)
                    <div class="mt-8 max-w-2xl">{{ $note }}</div>
                @endisset
            </div>

            @if ($hasAside)
                <div class="lg:col-span-5 min-w-0">{{ $aside }}</div>
            @endif
        </div>
    </div>
</section>
